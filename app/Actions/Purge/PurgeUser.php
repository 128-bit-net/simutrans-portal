<?php

declare(strict_types=1);

namespace App\Actions\Purge;

use App\Actions\Purge\Data\PurgeUserResult;
use App\Console\Commands\Attachment\StripImageMetadataCommand;
use App\Models\Article;
use App\Models\Attachment;
use App\Models\User;
use App\Repositories\UserRepository;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;

/**
 * 論理削除済みのユーザー（退会・BAN）を、記事・添付・紐づくデータとファイルごと物理削除する。
 *
 * 記事は論理削除されていないものも含めて全部消す。記事・添付は1件ずつ確定するので、途中で止まっても次回の実行で続きから消せる。
 * ファイル（user/{id} ディレクトリ）はユーザーの行より先に消す。行を消した後ではユーザーが抽出されず、やり直せないため。
 */
final class PurgeUser
{
    public function __construct(
        private readonly PurgeArticle $purgeArticle,
        private readonly PurgeAttachment $purgeAttachment,
        private readonly UserRepository $userRepository,
        private readonly FindAttachmentReferrers $findAttachmentReferrers,
    ) {}

    /**
     * @param  Closure():bool  $hasTime  まだ次の対象に手を付けてよいか
     * @param  (Closure(int):void)|null  $onArticlePurged  記事を1件消すたびに呼ぶ（途中で例外になっても、消した記事を記録できるように）
     */
    public function __invoke(User $user, Closure $hasTime, ?Closure $onArticlePurged = null): PurgeUserResult
    {
        $this->ensurePurgeable($user);

        $articleIds = [];
        $articles = Article::withTrashed()->withUserTrashed()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get();
        foreach ($articles as $article) {
            if (! $hasTime()) {
                return new PurgeUserResult(false, $articleIds, []);
            }

            ($this->purgeArticle)($article);
            $articleIds[] = $article->id;
            if ($onArticlePurged instanceof Closure) {
                $onArticlePurged($article->id);
            }
        }

        if (! $hasTime()) {
            return new PurgeUserResult(false, $articleIds, []);
        }

        // プロフィール画像・記事に付けていない添付
        foreach (Attachment::query()->where('user_id', $user->id)->get() as $attachment) {
            ($this->purgeAttachment)($attachment);
        }

        $this->deleteDirectory(Storage::disk('public'), $this->userDirectory($user));
        $this->deleteDirectory(Storage::disk('local'), StripImageMetadataCommand::BACKUP_DIRECTORY.'/'.$this->userDirectory($user));

        $inviteeIds = DB::transaction(fn (): array => $this->deleteRows($user));

        return new PurgeUserResult(true, $articleIds, $inviteeIds);
    }

    /**
     * ユーザーの添付を、他のユーザーの記事・プロフィールが本文などで使っているか（添付が付いていなくても使える。FindAttachmentReferrers）
     */
    public function isUsedByOthers(User $user): bool
    {
        foreach (Attachment::query()->where('user_id', $user->id)->get() as $attachment) {
            foreach (($this->findAttachmentReferrers)($attachment) as $referrer) {
                if ($referrer['user_id'] !== $user->id) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<int> 招待元を外したユーザー
     */
    private function deleteRows(User $user): array
    {
        $userId = $user->id;

        DB::table('personal_access_tokens')
            ->where('tokenable_type', $user->getMorphClass())
            ->where('tokenable_id', $userId)
            ->delete();
        DB::table('sessions')->where('user_id', $userId)->delete();
        DB::table('password_resets')->where('email', $user->email)->delete();
        DB::table('redirects')->where('user_id', $userId)->delete();

        $batchIds = DB::table('article_closure_batches')->where('user_id', $userId)->pluck('id');
        DB::table('article_closure_items')->whereIn('batch_id', $batchIds)->delete();
        DB::table('article_closure_batches')->whereIn('id', $batchIds)->delete();

        $listIds = DB::table('mylists')->where('user_id', $userId)->pluck('id');
        DB::table('mylist_items')->whereIn('list_id', $listIds)->delete();
        DB::table('mylists')->whereIn('id', $listIds)->delete();

        // 記事の行は消えているが、集計は投稿者の user_id でも持っている
        foreach (['view_counts', 'conversion_counts', 'login_histories', 'profiles'] as $table) {
            DB::table($table)->where('user_id', $userId)->delete();
        }

        DB::table('tags')->where('created_by', $userId)->update(['created_by' => null]);
        DB::table('tags')->where('last_modified_by', $userId)->update(['last_modified_by' => null]);

        // 論理削除済みの被招待者も含めるため、モデルを通さずに更新する
        /** @var list<int> $inviteeIds */
        $inviteeIds = DB::table('users')->where('invited_by', $userId)->orderBy('id')->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)->all();
        DB::table('users')->where('invited_by', $userId)->update(['invited_by' => null]);

        $user->forceDelete();

        return $inviteeIds;
    }

    private function ensurePurgeable(User $user): void
    {
        if (! $user->trashed()) {
            throw new LogicException(sprintf('論理削除されていないユーザーは物理削除できません: user_id=%d', $user->id));
        }

        // attachments.user_id は CASCADE なので、他人の記事・プロフィールに付いた添付があると、ユーザーを消した時点で他人のページが壊れる
        if ($this->userRepository->hasAttachmentsOnOthersContent($user) || $this->isUsedByOthers($user)) {
            throw new LogicException(sprintf('他のユーザーの記事・プロフィールが添付を使っているため物理削除できません: user_id=%d', $user->id));
        }
    }

    /**
     * id が空や0だと user/ 全体を消してしまうので、正の整数であることを確かめてからパスを作る
     */
    private function userDirectory(User $user): string
    {
        if ($user->id <= 0) {
            throw new LogicException('ユーザーIDが不正です');
        }

        return 'user/'.$user->id;
    }

    private function deleteDirectory(Filesystem $filesystem, string $directory): void
    {
        // exists() はディレクトリも判定する（Flysystem の has）
        if (! $filesystem->exists($directory)) {
            return;
        }

        if (! $filesystem->deleteDirectory($directory)) {
            throw new RuntimeException(sprintf('ディレクトリを削除できません: %s', $directory));
        }
    }
}
