<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\ArticlePostType;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Repositories\Concerns\ArticleQueryConcern;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\LazyCollection;

class ArticleRepository
{
    use ArticleQueryConcern;

    public function __construct(public Article $model) {}

    /**
     * @param  mixed[]  $data
     */
    public function store(array $data): Article
    {
        return $this->model->create($data);
    }

    /**
     * @param  mixed[]  $data
     */
    public function update(Article $article, array $data): Article
    {
        $article->update($data);

        return $article;
    }

    /**
     * 物理削除の対象（指定日時より前に論理削除された記事）を古い順に取得する。
     * 論理削除済みユーザーの記事はグローバルスコープで外れる（ユーザーの物理削除で一緒に消す）
     *
     * @return Collection<int,Article>
     */
    public function findPurgeTargets(CarbonImmutable $deletedBefore, int $limit): Collection
    {
        return $this->model->onlyTrashed()
            ->where('deleted_at', '<', $deletedBefore)
            ->orderBy('deleted_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    public function destroy(Article $article): void
    {
        if ($article->trashed()) {
            return;
        }

        $article->delete();
    }

    /**
     * 添付ファイルを関連付ける
     *
     * @param  array<int|string>  $attachmentsIds
     */
    public function syncAttachments(Article $article, array $attachmentsIds): void
    {
        if (! $article->user) {
            return;
        }

        // add
        $attachments = $article->user->myAttachments()->find($attachmentsIds);
        $article->attachments()->saveMany($attachments);

        // remove（対象外の添付は一括でデタッチ。個別に取得・保存する必要はない）
        $article->attachments()->whereNotIn('id', $attachments->modelKeys())->update([
            'attachmentable_type' => null,
            'attachmentable_id' => null,
        ]);
    }

    /**
     * 記事を関連付ける
     *
     * @param  array<int|string>  $articleIds
     */
    public function syncArticles(Article $article, array $articleIds): void
    {
        $result = $article->articles()->sync($articleIds);
        logger('[ArticleRepository] syncArticles', $result);
    }

    /**
     * カテゴリを関連付ける
     *
     * @param  array<int|string>  $categoryIds
     */
    public function syncCategories(Article $article, array $categoryIds): void
    {
        $article->categories()->sync($categoryIds);
    }

    /**
     * タグを関連付ける
     *
     * @param  array<int|string>  $tagIds
     */
    public function syncTags(Article $article, array $tagIds): void
    {
        $article->tags()->sync($tagIds);
    }

    /**
     * リンク切れチェック対象の記事
     *
     * @return LazyCollection<int,Article>
     */
    public function cursorCheckLink(): LazyCollection
    {
        $builder = $this->model
            ->withoutGlobalScopes()
            ->select('articles.id', 'articles.user_id', 'articles.title', 'articles.slug', 'articles.post_type', 'articles.contents')
            ->where('articles.post_type', ArticlePostType::AddonIntroduction->value)
            ->where(
                fn ($query) => $query
                    ->whereNull('articles.contents->exclude_link_check')
                    ->orWhere('articles.contents->exclude_link_check', false)
            );

        $this->joinActiveUsers($builder);
        $this->wherePublished($builder);

        return $builder
            ->with('user:id,email')
            ->orderBy('articles.id')
            ->cursor();
    }

    /**
     * 指定時刻を過ぎた予約記事
     *
     * @return LazyCollection<int,Article>
     */
    public function cursorReservations(CarbonImmutable $date): LazyCollection
    {
        $builder = $this->model
            ->select('articles.*')
            ->withoutGlobalScopes()
            ->whereNull('articles.deleted_at')
            ->where('articles.status', ArticleStatus::Reservation->value)
            ->where('articles.published_at', '<=', $date);

        $this->joinActiveUsers($builder);

        return $builder->orderBy('articles.published_at')->cursor();
    }
}
