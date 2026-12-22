<?php

declare(strict_types=1);

namespace App\Http\Resources\Mypage;

use App\Constants\DefaultThumbnail;
use App\Enums\ArticlePostType;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\MyListItem as ModelsMyListItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class MyListItem extends JsonResource
{
    /** @var ModelsMyListItem */
    public $resource;

    /**
     * @param  Request  $request
     * @return array<string, mixed>
     */
    #[\Override]
    public function toArray($request)
    {
        /** @var Article|null $article */
        $article = $this->resource->article;

        return [
            'id' => $this->resource->id,
            'note' => $this->resource->note,
            'position' => $this->resource->position,
            'created_at' => $this->resource->created_at?->format('Y/m/d H:i'),
            'article' => $article?->status === ArticleStatus::Publish
                ? $this->publicArticle($article)
                : $this->privateArticle(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function publicArticle(Article $article): array
    {
        return [
            'id' => $article->id,
            'title' => $article->title,
            'url' => $article->showUrl(),
            'download_url' => $this->when($article->post_type === ArticlePostType::AddonPost, route('articles.download', ['article' => $article->id])),
            'addon_page_url' => $this->when($article->post_type === ArticlePostType::AddonIntroduction, route('articles.conversion', ['article' => $article->id])),
            'thumbnail' => $article->thumbnail_url ?? Storage::url(DefaultThumbnail::NO_THUMBNAIL),
            'user' => [
                'name' => $article->user->name,
                'avatar' => $article->user->profile->avatar->thumbnail ?? Storage::url(DefaultThumbnail::NO_AVATAR),
            ],
            'published_at' => $article->published_at?->format('Y/m/d H:i'),
        ];
    }

    /**
     * 非公開の記事と、削除・退会で読み込めない記事
     *
     * @return array<string, mixed>
     */
    private function privateArticle(): array
    {
        return [
            'id' => $this->resource->article_id,
            'title' => '非公開記事',
        ];
    }
}
