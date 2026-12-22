<?php

declare(strict_types=1);

namespace App\Actions\Article;

use App\Actions\Article\Data\UpdateArticleData;
use App\Actions\Redirect\AddRedirect;
use App\Enums\ArticleStatus;
use App\Events\Article\ArticleUpdated;
use App\Jobs\Article\JobUpdateRelated;
use App\Models\Article;
use App\Repositories\ArticleRepository;
use Carbon\CarbonImmutable;

class UpdateArticle
{
    public function __construct(
        private ArticleRepository $articleRepository,
        private CarbonImmutable $now,
        private DecidePublishedAt $decidePublishedAt,
        private SyncRelatedModels $syncRelatedModels,
        private AddRedirect $addRedirect,
    ) {}

    public function __invoke(Article $article, UpdateArticleData $updateArticleData): Article
    {
        $notYetPublished = is_null($article->published_at);
        $withoutUpdateModifiedAt = $updateArticleData->withoutUpdateModifiedAt;
        $followRedirect = $updateArticleData->followRedirect;
        if ($followRedirect) {
            $oldSlug = $article->slug;
        }

        $articleStatus = ArticleStatus::from($updateArticleData->article->status);

        $newData = [
            'title' => $updateArticleData->article->title,
            'slug' => $updateArticleData->article->slug,
            'status' => $articleStatus,
            'contents' => $updateArticleData->article->contents,
        ];
        if ($this->shouldDecidePublishedAt($article, $articleStatus)) {
            $newData['published_at'] = ($this->decidePublishedAt)($updateArticleData->article->publishedAt, $articleStatus);
        }

        if ($this->shouldUpdateModifiedAt($withoutUpdateModifiedAt)) {
            $newData['modified_at'] = $this->now->toDateTimeString();
        }

        $this->articleRepository->update($article, $newData);

        ($this->syncRelatedModels)($article, $updateArticleData->article);

        // $article->slugはarticleRepository->update()による保存後、Slugable::setSlugAttribute()で
        // urlencode()済みの値に更新されている。AddRedirectは両方の引数にこの形式を期待する。
        if ($followRedirect && $oldSlug !== $article->slug && $article->user) {
            ($this->addRedirect)($article->user, $oldSlug, $article->slug);
        }

        dispatch(new JobUpdateRelated($article->id));

        $shouldNotify = $updateArticleData->shouldNotify && ! $withoutUpdateModifiedAt;
        event(new ArticleUpdated($article, $shouldNotify, $notYetPublished));

        return $article->fresh() ?? $article;
    }

    /**
     * 公開日時を決め直すか。予約にする・予約をやめる・初めて公開するときだけで、
     * 公開歴のある記事を公開に戻しても元の公開日時を保つ
     */
    private function shouldDecidePublishedAt(Article $article, ArticleStatus $articleStatus): bool
    {
        if ($article->is_reservation || $articleStatus === ArticleStatus::Reservation) {
            return true;
        }

        return is_null($article->published_at)
            && $article->is_inactive
            && $articleStatus === ArticleStatus::Publish;
    }

    private function shouldUpdateModifiedAt(bool $withoutUpdateModifiedAt): bool
    {
        return ! $withoutUpdateModifiedAt;
    }
}
