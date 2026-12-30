<?php

declare(strict_types=1);

namespace Tests\Feature\Repositories\ArticleRepository;

use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\Contents\AddonIntroductionContent;
use App\Repositories\ArticleRepository;
use Illuminate\Support\LazyCollection;
use Tests\Feature\TestCase;

class CursorCheckLinkTest extends TestCase
{
    private ArticleRepository $articleRepository;

    private Article $article;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->articleRepository = app(ArticleRepository::class);
        $this->article = Article::factory()->addonIntroduction()->publish()->create([
            'contents' => [
                'link' => '/not_found_url',
                'exclude_link_check' => false,
            ],
        ]);
    }

    public function test(): void
    {
        Article::factory()->page()->create();
        $lazyCollection = $this->articleRepository->cursorCheckLink();

        $this->assertInstanceOf(LazyCollection::class, $lazyCollection);
        $this->assertCount(1, $lazyCollection, 'アドオン紹介記事のみ取得できること');
    }

    public function test処理順(): void
    {
        // slug・公開日時・更新日時のどのインデックスで読んでも、ID の順と逆になるようにする
        $this->article->update(['slug' => 'z', 'published_at' => now()->subDay(), 'modified_at' => now()->subDay()]);
        $second = Article::factory()->addonIntroduction()->publish()->create([
            'user_id' => $this->article->user_id,
            'slug' => 'a',
            'published_at' => now()->subDays(3),
            'modified_at' => now()->subDays(3),
            'contents' => ['link' => '/other_url', 'exclude_link_check' => false],
        ]);

        $this->assertSame([$this->article->id, $second->id], $this->articleRepository->cursorCheckLink()->pluck('id')->all());
    }

    public function testチェック無効(): void
    {
        $contents = $this->article->contents;
        assert($contents instanceof AddonIntroductionContent);
        $contents->exclude_link_check = true;

        $this->article->update([
            'contents' => $contents,
        ]);

        $lazyCollection = $this->articleRepository->cursorCheckLink();

        $this->assertInstanceOf(LazyCollection::class, $lazyCollection);
        $this->assertEmpty($lazyCollection, 'チェック無効の記事は取得できないこと');
    }

    public function test公開以外のステータス(): void
    {
        $this->article->update(['status' => ArticleStatus::Draft]);
        $lazyCollection = $this->articleRepository->cursorCheckLink();

        $this->assertInstanceOf(LazyCollection::class, $lazyCollection);
        $this->assertEmpty($lazyCollection, '非公開記事は取得できないこと');
    }

    public function test論理削除(): void
    {
        $this->article->delete();
        $lazyCollection = $this->articleRepository->cursorCheckLink();

        $this->assertInstanceOf(LazyCollection::class, $lazyCollection);
        $this->assertEmpty($lazyCollection, '削除済み記事は取得できないこと');
    }
}
