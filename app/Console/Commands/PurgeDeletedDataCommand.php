<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Purge\PurgeArticle;
use App\Actions\Purge\PurgeUser;
use App\Models\Article;
use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\UserRepository;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * 論理削除から猶予期間が過ぎたユーザー・記事を、紐づくデータとファイルごと物理削除する。取り消せない。
 *
 * 決めた理由は docs/adr/0007-purge-soft-deleted-data.md
 */
class PurgeDeletedDataCommand extends Command
{
    /**
     * 設定の誤り（0 や負の値）で論理削除した直後のデータまで消さないための下限
     */
    public const int MIN_GRACE_DAYS = 30;

    protected $signature = 'app:purge-deleted-data
        {--dry-run : 対象の ID を表示するだけで削除しない}';

    protected $description = '論理削除から猶予期間が過ぎたユーザー・記事を、添付ファイルごと物理削除する';

    /**
     * @var list<int>
     */
    private array $purgedUserIds = [];

    /**
     * @var list<int>
     */
    private array $partialUserIds = [];

    /**
     * @var list<int>
     */
    private array $purgedArticleIds = [];

    /**
     * 失敗した対象と例外のクラス名。SQL の例外はメッセージにメールアドレスなどの値が入るため、監査ログにはメッセージを書かない
     *
     * @var list<string>
     */
    private array $failures = [];

    /**
     * @var list<string>
     */
    private array $articleFailures = [];

    public function handle(
        UserRepository $userRepository,
        ArticleRepository $articleRepository,
        PurgeUser $purgeUser,
        PurgeArticle $purgeArticle,
    ): int {
        $graceDays = (int) config('purge.grace_days');
        if ($graceDays < self::MIN_GRACE_DAYS) {
            $this->error(sprintf('猶予期間が短すぎます: %d日（%d日以上にしてください）', $graceDays, self::MIN_GRACE_DAYS));

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! config('purge.enabled')) {
            $this->info('物理削除は無効です（PURGE_ENABLED=false）');

            return self::SUCCESS;
        }

        $deletedBefore = CarbonImmutable::now()->subDays($graceDays);
        $users = $userRepository->findPurgeTargets($deletedBefore, (int) config('purge.max_users_per_run'));
        $articles = $articleRepository->findPurgeTargets($deletedBefore, (int) config('purge.max_articles_per_run'));

        // 他のユーザーの記事・プロフィールに添付が付いている、または本文などで使われているユーザーは消すと他人のページが壊れる
        $blockedUserIds = $userRepository->findBlockedPurgeTargetIds($deletedBefore);
        $users = $users->reject(function (User $user) use ($purgeUser, &$blockedUserIds): bool {
            if (! $purgeUser->isUsedByOthers($user)) {
                return false;
            }

            $blockedUserIds[] = $user->id;

            return true;
        })->values();
        if ($blockedUserIds !== []) {
            sort($blockedUserIds);
            $this->warn('他のユーザーの記事・プロフィールが添付を使っているため消せないユーザー: '.implode(', ', $blockedUserIds));
        }

        if ($dryRun) {
            $this->printTargets($deletedBefore, $users, $articles);

            return self::SUCCESS;
        }

        $deadline = microtime(true) + (float) config('purge.time_budget_seconds');
        $hasTime = fn (): bool => microtime(true) < $deadline;

        foreach ($users as $user) {
            if (! $hasTime()) {
                break;
            }

            $this->purgeUser($purgeUser, $user, $hasTime);
        }

        foreach ($articles as $article) {
            if (! $hasTime()) {
                break;
            }

            $this->purgeArticle($purgeArticle, $article);
        }

        $this->info(sprintf(
            '物理削除: ユーザー%d件（途中まで%d件）・記事%d件（ユーザーの記事を除く）・失敗%d件',
            count($this->purgedUserIds),
            count($this->partialUserIds),
            count($this->purgedArticleIds),
            count($this->failures),
        ));
        if ($this->purgedArticleIds !== [] || $this->articleFailures !== []) {
            $this->writeAuditLog('論理削除済み記事の物理削除', [
                'articleIds' => $this->purgedArticleIds,
                'failures' => $this->articleFailures,
            ]);
        }

        return $this->failures === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  \Closure():bool  $hasTime
     */
    private function purgeUser(PurgeUser $purgeUser, User $user, \Closure $hasTime): void
    {
        $articleIds = [];
        $result = null;
        $failure = null;
        try {
            $result = $purgeUser($user, $hasTime, function (int $articleId) use (&$articleIds): void {
                $articleIds[] = $articleId;
            });
        } catch (Throwable $throwable) {
            $failure = $this->recordFailure('user_id='.$user->id, $throwable);
        }

        if ($result?->completed === true) {
            $this->purgedUserIds[] = $user->id;
        } elseif ($result !== null || $articleIds !== []) {
            $this->partialUserIds[] = $user->id;
        }

        // 1件ずつ書く。途中でプロセスが落とされても、そこまでに消したものは記録に残る
        $this->writeAuditLog('論理削除済みユーザーの物理削除', [
            'userId' => $user->id,
            'completed' => $result?->completed === true,
            'articleIds' => $articleIds,
            'inviteeIds' => $result->inviteeIds ?? [],
            'failure' => $failure,
        ]);
    }

    private function purgeArticle(PurgeArticle $purgeArticle, Article $article): void
    {
        try {
            $purgeArticle($article);
            $this->purgedArticleIds[] = $article->id;
        } catch (Throwable $throwable) {
            $this->articleFailures[] = $this->recordFailure('article_id='.$article->id, $throwable);
        }
    }

    /**
     * SQL の例外はメッセージに値（メールアドレスなど）が入るので、値を除いた SQL だけを報告する
     */
    private function recordFailure(string $target, Throwable $throwable): string
    {
        report($throwable instanceof QueryException
            ? new RuntimeException(sprintf('物理削除に失敗: %s: SQLSTATE[%s] %s', $target, $throwable->getCode(), $throwable->getSql()))
            : $throwable);

        $failure = sprintf('%s: %s', $target, $throwable::class);
        $this->failures[] = $failure;
        $this->error($failure);

        return $failure;
    }

    /**
     * @param  iterable<User>  $users
     * @param  iterable<Article>  $articles
     */
    private function printTargets(CarbonImmutable $deletedBefore, iterable $users, iterable $articles): void
    {
        $this->info(sprintf('%s より前に論理削除されたもの（1回の実行で消す分だけ）', $deletedBefore->toDateTimeString()));

        $userRows = [];
        foreach ($users as $user) {
            $userRows[] = [
                $user->id,
                $user->deleted_at?->toDateTimeString(),
                Article::withTrashed()->withUserTrashed()->where('user_id', $user->id)->count(),
            ];
        }

        $this->table(['user_id', 'deleted_at', '記事数'], $userRows);

        $articleRows = [];
        foreach ($articles as $article) {
            $articleRows[] = [$article->id, $article->user_id, $article->deleted_at?->toDateTimeString()];
        }

        $this->table(['article_id', 'user_id', 'deleted_at'], $articleRows);
    }

    /**
     * 監査ログには ID だけを残す（名前・タイトルは書き戻さない）。
     * 本番では Discord にも送られ、送信の失敗で例外になり得るので、失敗しても処理は止めない
     *
     * @param  array<string, mixed>  $context
     */
    private function writeAuditLog(string $message, array $context): void
    {
        try {
            Log::channel('audit')->info($message, $context);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
