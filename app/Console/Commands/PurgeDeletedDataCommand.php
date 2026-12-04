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
use Illuminate\Support\Facades\Log;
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
     * @var array<int, list<int>>
     */
    private array $userArticleIds = [];

    /**
     * @var array<int, list<int>>
     */
    private array $inviteeIds = [];

    /**
     * 失敗した対象と例外のクラス名。SQL の例外はメッセージにメールアドレスなどの値が入るため、監査ログにはメッセージを書かない（詳細は report() のエラーログ）
     *
     * @var list<string>
     */
    private array $failures = [];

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

        $blockedUserIds = $userRepository->findBlockedPurgeTargetIds($deletedBefore);
        if ($blockedUserIds !== []) {
            $this->warn('他のユーザーの記事・プロフィールに添付が付いているため消せないユーザー: '.implode(', ', $blockedUserIds));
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
        $this->writeAuditLog();

        return $this->failures === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  \Closure():bool  $hasTime
     */
    private function purgeUser(PurgeUser $purgeUser, User $user, \Closure $hasTime): void
    {
        try {
            $result = $purgeUser($user, $hasTime);
        } catch (Throwable $throwable) {
            report($throwable);
            $this->failures[] = sprintf('user_id=%d: %s', $user->id, $throwable::class);
            $this->error(end($this->failures));

            return;
        }

        if ($result->articleIds !== []) {
            $this->userArticleIds[$user->id] = $result->articleIds;
        }

        if ($result->inviteeIds !== []) {
            $this->inviteeIds[$user->id] = $result->inviteeIds;
        }

        if ($result->completed) {
            $this->purgedUserIds[] = $user->id;
        } else {
            $this->partialUserIds[] = $user->id;
        }
    }

    private function purgeArticle(PurgeArticle $purgeArticle, Article $article): void
    {
        try {
            $purgeArticle($article);
            $this->purgedArticleIds[] = $article->id;
        } catch (Throwable $throwable) {
            report($throwable);
            $this->failures[] = sprintf('article_id=%d: %s', $article->id, $throwable::class);
            $this->error(end($this->failures));
        }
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
     * 本番では Discord にも送られ、送信の失敗で例外になり得るので、1回の実行につき1行にまとめ、失敗しても処理は止めない
     */
    private function writeAuditLog(): void
    {
        if ($this->purgedUserIds === [] && $this->partialUserIds === [] && $this->purgedArticleIds === [] && $this->failures === []) {
            return;
        }

        try {
            Log::channel('audit')->info('論理削除済みデータの物理削除', [
                'userIds' => $this->purgedUserIds,
                'partialUserIds' => $this->partialUserIds,
                'userArticleIds' => $this->userArticleIds,
                'articleIds' => $this->purgedArticleIds,
                'inviteeIds' => $this->inviteeIds,
                'failures' => $this->failures,
            ]);
        } catch (Throwable $throwable) {
            report($throwable);
        }
    }
}
