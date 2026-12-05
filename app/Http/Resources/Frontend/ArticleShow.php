<?php

declare(strict_types=1);

namespace App\Http\Resources\Frontend;

use App\Enums\ArticlePostType;
use App\Models\Article as ModelsArticle;
use App\Models\Attachment\FileInfo;
use App\Models\User\Profile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ArticleShow extends JsonResource
{
    /** @var ModelsArticle */
    public $resource;

    /**
     * @param  Request  $request
     * @return array<mixed>
     */
    #[\Override]
    public function toArray($request)
    {
        return [
            'id' => $this->resource->id,
            'title' => $this->resource->title,
            'slug' => $this->resource->slug,
            'post_type' => $this->resource->post_type,
            'download_url' => $this->when($this->resource->post_type === ArticlePostType::AddonPost, route('articles.download', ['article' => $this->resource->id])),
            'addon_page_url' => $this->when($this->resource->post_type === ArticlePostType::AddonIntroduction, route('articles.conversion', ['article' => $this->resource->id])),
            'contents' => $this->resource->contents,
            'user' => [
                'id' => $this->resource->user->id,
                'name' => $this->resource->user->name,
                'nickname' => $this->resource->user->nickname,
                'profile' => $this->when($this->resource->user->profile instanceof Profile, function (): array {
                    /** @var Profile $profile */
                    $profile = $this->resource->user->profile;

                    return [
                        'data' => $profile->data,
                        'attachments' => $profile->attachments->map(fn ($attachment): array => [
                            'id' => $attachment->id,
                            'thumbnail' => $attachment->original,
                            'original_name' => $attachment->original_name,
                        ]),
                    ];
                }),
            ],
            'categories' => $this->resource->categories->map(fn ($category): array => [
                'id' => $category->id,
                'type' => $category->type->value,
                'slug' => $category->slug,
            ]),
            'tags' => $this->resource->tags->map(fn ($tag): array => [
                'id' => $tag->id,
                'name' => $tag->name,
            ]),
            'articles' => $this->resource->articles->map(fn ($article): array => [
                'id' => $article->id,
                'title' => $article->title,
            ]),
            'relatedArticles' => $this->resource->relatedArticles->map(fn ($article): array => [
                'id' => $article->id,
                'title' => $article->title,
            ]),
            // 記事詳細の「似ているアドオン」（SimilarAddonFinder）。表示のときだけ読み込む
            'similarAddons' => $this->whenLoaded('similarAddons', fn () => $this->resource->getRelation('similarAddons')->map(fn (ModelsArticle $article): array => [
                'id' => $article->id,
                'title' => $article->title,
                // サイト内のパスで渡す。絶対 URL だと、APP_URL と表示中の origin がずれたときに Link が別タブで開く
                'url' => $article->showUrl(absolute: false),
                'user' => ['name' => $article->user->name],
            ])),
            'attachments' => $this->resource->attachments->map(fn ($attachment): array => [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'thumbnail' => $attachment->thumbnail,
                // 画像だけ元画像の URL を渡す。アドオンのファイルは、ダウンロード数の計測と回数制限を通さずに取れないようにする。
                // Collection の中では when() の値が取り除かれず {} になるので、配列の展開で出し分ける
                ...($attachment->is_image ? ['url' => $attachment->original] : []),
                'size' => $attachment->size,
                'fileInfo' => $this->when($attachment->fileInfo instanceof FileInfo, function () use ($attachment): array {
                    /** @var FileInfo $fileInfo */
                    $fileInfo = $attachment->fileInfo;

                    return [
                        'data' => [
                            'dats' => $fileInfo->getDats(),
                            'tabs' => $fileInfo->getTabs(),
                            'paks_metadata' => $fileInfo->getPaksMetadata(),
                        ],
                    ];
                }),
            ]),
            'published_at' => $this->resource->published_at?->format('Y/m/d H:i'),
            'modified_at' => $this->resource->modified_at?->format('Y/m/d H:i'),
        ];
    }
}
