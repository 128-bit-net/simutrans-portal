<?php

declare(strict_types=1);

namespace App\Repositories\Article;

use App\Enums\CategoryType;
use App\Models\Article;
use App\Repositories\Concerns\ArticleQueryConcern;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * 記事詳細の「似ているアドオン」の候補
 *
 * 候補は、公開中のアドオン投稿・紹介のうち、自分・同じ作者・手動の関連記事（どちら向きも）を除き、
 * 種類と pak をそれぞれ 1 つ以上共有するもの。pak の any（Pak問わず）はどの pak とも一致する。
 */
class SimilarAddonRepository
{
    use ArticleQueryConcern;

    public function __construct(public Article $model) {}

    /**
     * 候補を、タイトルの比較に要る列だけで返す（本文は読まない）
     *
     * @param  list<int>  $addonCategoryIds  元の記事の種類
     * @param  list<int>  $pakCategoryIds  元の記事の pak
     * @return Collection<int, Article>
     */
    public function getCandidates(Article $article, array $addonCategoryIds, array $pakCategoryIds, bool $matchesAnyPak): Collection
    {
        if ($addonCategoryIds === [] || $pakCategoryIds === []) {
            return new Collection;
        }

        $query = $this->model->query()
            ->select(['articles.id', 'articles.user_id', 'articles.title', 'articles.slug', 'articles.published_at'])
            ->withoutGlobalScopes()
            ->where('articles.id', '<>', $article->id)
            ->where('articles.user_id', '<>', $article->user_id);

        $this->joinActiveUsers($query);
        $this->wherePublished($query);
        $this->whereAddonPostTypes($query);

        $morphClass = $article->getMorphClass();
        $query
            // この記事から関連付けた記事
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')
                ->from('articlables')
                ->where('articlables.articlable_type', $morphClass)
                ->where('articlables.articlable_id', $article->id)
                ->whereColumn('articlables.article_id', 'articles.id'))
            // この記事を関連付けた記事
            ->whereNotExists(fn (QueryBuilder $q) => $q->selectRaw('1')
                ->from('articlables')
                ->where('articlables.articlable_type', $morphClass)
                ->whereColumn('articlables.articlable_id', 'articles.id')
                ->where('articlables.article_id', $article->id))
            ->whereExists(fn (QueryBuilder $q) => $q->selectRaw('1')
                ->from('article_category as similar_addon')
                ->whereColumn('similar_addon.article_id', 'articles.id')
                ->whereIn('similar_addon.category_id', $addonCategoryIds))
            ->whereExists(function (QueryBuilder $q) use ($pakCategoryIds, $matchesAnyPak): void {
                $q->selectRaw('1')
                    ->from('article_category as similar_pak')
                    ->join('categories as similar_pak_category', 'similar_pak_category.id', '=', 'similar_pak.category_id')
                    ->whereColumn('similar_pak.article_id', 'articles.id')
                    ->where('similar_pak_category.type', CategoryType::Pak);
                // 元の記事が any なら pak を持つ記事すべて。そうでなければ同じ pak か any の記事
                if (! $matchesAnyPak) {
                    $q->where(fn (QueryBuilder $or) => $or
                        ->whereIn('similar_pak_category.id', $pakCategoryIds)
                        ->orWhere('similar_pak_category.slug', 'any'));
                }
            });

        return $query->get();
    }

    /**
     * 同点の並べ替えに使うタグと pak を読み込む
     *
     * categories には pak だけが入る（種類などは入らない）。表示に分類を使うときは別に読み込む。
     *
     * @param  Collection<int, Article>  $articles
     */
    public function loadTagsAndPaks(Collection $articles): void
    {
        $articles->load([
            'tags:tags.id',
            'categories' => fn ($query) => $query->select(['categories.id', 'categories.type', 'categories.slug'])
                ->where('categories.type', CategoryType::Pak),
        ]);
    }

    /**
     * 表示に使う作者（名前と、記事の URL に使うニックネーム）を読み込む
     *
     * @param  Collection<int, Article>  $articles
     */
    public function loadUsers(Collection $articles): void
    {
        $articles->load('user:id,name,nickname');
    }
}
