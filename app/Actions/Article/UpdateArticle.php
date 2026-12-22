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
        // 予約中の published_at は公開の予定なので、公開歴は予約にする前の値で見る
        $lastPublishedAt = $article->is_reservation ? $article->original_published_at : $article->published_at;
        $notYetPublished = is_null($lastPublishedAt);
        $withoutUpdateModifiedAt = $updateArticleData->withoutUpdateModifiedAt;
        $shouldNotify = $updateArticleData->shouldNotify && ! $withoutUpdateModifiedAt;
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
        if ($articleStatus === ArticleStatus::Reservation) {
            $newData['published_at'] = ($this->decidePublishedAt)($updateArticleData->article->publishedAt, $articleStatus);
            $newData['original_published_at'] = $lastPublishedAt;
            $newData['notify_on_publish'] = $shouldNotify;
        } elseif ($article->is_reservation) {
            // 予約をやめる。公開歴のある記事は元の公開日時に戻す
            $newData['published_at'] = $lastPublishedAt ?? ($this->decidePublishedAt)(null, $articleStatus);
            $newData['original_published_at'] = null;
            $newData['notify_on_publish'] = false;
        } elseif ($notYetPublished && $article->is_inactive && $articleStatus === ArticleStatus::Publish) {
            // 初めて公開する。公開歴のある記事を公開に戻しても元の公開日時を保つ
            $newData['published_at'] = ($this->decidePublishedAt)(null, $articleStatus);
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

        event(new ArticleUpdated($article, $shouldNotify, $notYetPublished));

        return $article->fresh() ?? $article;
    }

    private function shouldUpdateModifiedAt(bool $withoutUpdateModifiedAt): bool
    {
        return ! $withoutUpdateModifiedAt;
    }
}
