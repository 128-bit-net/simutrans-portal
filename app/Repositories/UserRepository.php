<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\Attachment;
use App\Models\User;
use App\Models\User\Profile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class UserRepository
{
    public function __construct(public User $model) {}

    /**
     * マイページトップの数字（記事数・ファイル使用量・今月のPV/CV）を1クエリで取得する
     *
     * @return object{
     *     article_count: int|null,
     *     published_article_count: int|null,
     *     total_attachment_size: int|null,
     *     total_conversion_count: int|null,
     *     total_view_count: int|null
     * }
     */
    public function getSummary(User $user): object
    {
        $userId = $user->id;
        $period = now()->format('Ym');
        $articlesTable = (new Article)->getTable();
        $attachmentsTable = (new Attachment)->getTable();

        /** @var object{article_count: int|null, published_article_count: int|null, total_attachment_size: int|null, total_conversion_count: int|null, total_view_count: int|null} $result */
        $result = DB::query()
            ->selectSub(
                DB::table($articlesTable)
                    ->where('user_id', $userId)
                    ->whereNull('deleted_at')
                    ->selectRaw('COUNT(*)'),
                'article_count'
            )
            ->selectSub(
                DB::table($articlesTable)
                    ->where('user_id', $userId)
                    ->where('status', ArticleStatus::Publish)
                    ->whereNull('deleted_at')
                    ->selectRaw('COUNT(*)'),
                'published_article_count'
            )
            ->selectSub(
                DB::table($attachmentsTable)
                    ->where('user_id', $userId)
                    ->selectRaw('SUM(size)'),
                'total_attachment_size'
            )
            ->selectSub(
                DB::table('conversion_counts')
                    ->where('user_id', $userId)
                    ->where('type', 2)
                    ->where('period', $period)
                    ->selectRaw('SUM(count)'),
                'total_conversion_count'
            )
            ->selectSub(
                DB::table('view_counts')
                    ->where('user_id', $userId)
                    ->where('type', 2)
                    ->where('period', $period)
                    ->selectRaw('SUM(count)'),
                'total_view_count'
            )
            ->firstOrFail();

        return $result;
    }

    /**
     * 投稿記事を持つユーザー一覧取得
     *
     * @return Collection<int,User>
     */
    public function getForSearch(): Collection
    {
        return $this->model->query()
            ->select(['users.id', 'users.nickname', 'users.name'])
            ->whereExists(
                fn ($q) => $q->selectRaw(1)
                    ->from('articles as a')
                    ->whereColumn('a.user_id', 'users.id')
                    ->where('a.status', ArticleStatus::Publish)
                    ->whereNull('a.deleted_at')
            )
            ->orderBy('name', 'asc')
            ->get();
    }

    /**
     * 前方一致サジェスト用のユーザー一覧を取得
     *
     * @return Collection<int,User>
     */
    public function getForSuggest(string $prefix, int $limit = 20): Collection
    {
        return $this->model->query()
            ->select(['users.id', 'users.nickname', 'users.name'])
            ->whereExists(
                fn ($q) => $q->selectRaw(1)
                    ->from('articles as a')
                    ->whereColumn('a.user_id', 'users.id')
                    ->where('a.status', ArticleStatus::Publish)
                    ->whereNull('a.deleted_at')
            )
            ->where(function ($q) use ($prefix): void {
                $q->where('users.nickname', 'like', $prefix.'%')
                    ->orWhere('users.name', 'like', $prefix.'%');
            })
            ->orderBy('name', 'asc')
            ->limit($limit)
            ->get();
    }

    /**
     * 投稿記事を持つユーザー一覧取得（記事件数つき）
     *
     * @return Collection<int,User>
     */
    public function getForList(): Collection
    {
        return $this->model->query()
            ->select(['users.id', 'users.name', 'users.nickname', DB::raw('count(articles.id) as articles_count')])
            ->join('articles', function ($join): void {
                $join->on('articles.user_id', '=', 'users.id')
                    ->where('articles.status', ArticleStatus::Publish)
                    ->whereNull('articles.deleted_at');
            })
            ->groupBy('users.id')
            ->orderByRaw('COUNT(articles.id) DESC')
            ->get();
    }

    /**
     * @param  mixed[]  $data
     */
    public function store(array $data): User
    {
        return $this->model->create($data);
    }

    /**
     * @param  mixed[]  $data
     */
    public function update(User $user, array $data): User
    {
        $user->update($data);

        return $user;
    }

    public function destroy(User $user): void
    {
        $user->delete();
    }

    /**
     * MFA設定が未完了のユーザー一覧を取得
     *
     * @return Collection<int, User>
     */
    public function findIncompleteMFAUsers(): Collection
    {
        return $this->model
            ->whereNotNull('two_factor_secret')
            ->whereNull('two_factor_confirmed_at')
            ->where('updated_at', '<', now()->subMinutes(15))
            ->get();
    }

    /**
     * 物理削除の対象（指定日時より前に論理削除されたユーザー）を古い順に取得する。
     * 他のユーザーの記事・プロフィールに添付が付いているユーザーは、消すと他人のページが壊れるので除く
     *
     * @param  list<int>  $exceptUserIds  ほかの理由で消せないユーザー（上限の枠を占め続けないよう、抽出の段階で除く）
     * @return Collection<int,User>
     */
    public function findPurgeTargets(CarbonImmutable $deletedBefore, int $limit, array $exceptUserIds = []): Collection
    {
        return $this->model->onlyTrashed()
            ->where('deleted_at', '<', $deletedBefore)
            ->whereNotIn('id', $exceptUserIds)
            ->whereNotExists(fn (Builder $builder) => $this->attachmentsOnOthersContent($builder))
            ->orderBy('deleted_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * 猶予期間を過ぎているが、他のユーザーの記事・プロフィールに添付が付いているため物理削除できないユーザーのID
     *
     * @param  list<int>  $alsoBlockedUserIds  ほかの理由で消せないユーザー（猶予期間を過ぎた論理削除済みのものだけを返す）
     * @return list<int>
     */
    public function findBlockedPurgeTargetIds(CarbonImmutable $deletedBefore, array $alsoBlockedUserIds = []): array
    {
        /** @var list<int> */
        return $this->model->onlyTrashed()
            ->where('deleted_at', '<', $deletedBefore)
            ->where(fn ($query) => $query
                ->whereExists(fn (Builder $builder) => $this->attachmentsOnOthersContent($builder))
                ->orWhereIn('id', $alsoBlockedUserIds))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function hasAttachmentsOnOthersContent(User $user): bool
    {
        return $this->model->withTrashed()
            ->whereKey($user->id)
            ->whereExists(fn (Builder $builder) => $this->attachmentsOnOthersContent($builder))
            ->exists();
    }

    /**
     * idまたはnicknameでユーザーを取得
     */
    public function firstOrFailByIdOrNickname(string $userIdOrNickname): User
    {
        return $this->model
            ->where(function ($q) use ($userIdOrNickname): void {
                if (is_numeric($userIdOrNickname)) {
                    $q->where('id', (int) $userIdOrNickname);
                } else {
                    $q->where('nickname', $userIdOrNickname);
                }
            })
            ->firstOrFail();
    }

    /**
     * users の行が持つ添付のうち、他のユーザーの記事（論理削除済みも含む）・プロフィールに付いているもの
     */
    private function attachmentsOnOthersContent(Builder $builder): void
    {
        $builder->selectRaw('1')
            ->from('attachments as t')
            ->whereColumn('t.user_id', 'users.id')
            ->where(function (Builder $q): void {
                $q->where(function (Builder $q): void {
                    $q->where('t.attachmentable_type', (new Article)->getMorphClass())
                        ->whereExists(fn (Builder $q) => $q->selectRaw('1')
                            ->from('articles as a')
                            ->whereColumn('a.id', 't.attachmentable_id')
                            ->whereColumn('a.user_id', '<>', 'users.id'));
                })->orWhere(function (Builder $q): void {
                    $q->where('t.attachmentable_type', (new Profile)->getMorphClass())
                        ->whereExists(fn (Builder $q) => $q->selectRaw('1')
                            ->from('profiles as p')
                            ->whereColumn('p.id', 't.attachmentable_id')
                            ->whereColumn('p.user_id', '<>', 'users.id'));
                });
            });
    }
}
