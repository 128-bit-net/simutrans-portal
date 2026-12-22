<?php

declare(strict_types=1);

namespace Tests\Feature\Controllers\Mypage\Article;

use App\Enums\ArticlePostType;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\User;
use App\Notifications\SendArticlePublished;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\TestCase;

class StoreTest extends TestCase
{
    private User $user;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_未ログイン(): void
    {
        $url = '/api/v2/articles';

        $testResponse = $this->postJson($url);
        $testResponse->assertUnauthorized();
    }

    public function test_投稿通知する(): void
    {
        Notification::fake();
        $url = '/api/v2/articles';

        $this->actingAs($this->user);

        $testResponse = $this->postJson($url, [
            'article' => $this->createArticle(),
            'should_notify' => true,
        ]);
        $testResponse->assertStatus(200);

        $article = Article::find($testResponse->json('article_id'));
        Notification::assertSentTo(
            $article,
            SendArticlePublished::class
        );
    }

    public function test_投稿通知しない(): void
    {
        Notification::fake();
        $url = '/api/v2/articles';

        $this->actingAs($this->user);

        $testResponse = $this->postJson($url, [
            'article' => $this->createArticle(),
            'should_notify' => false,
        ]);
        $testResponse->assertStatus(200);

        $article = Article::find($testResponse->json('article_id'));
        Notification::assertNotSentTo(
            $article,
            SendArticlePublished::class
        );
    }

    #[DataProvider('incompleteContents')]
    public function test_書きかけは下書きなら保存でき_公開や予約や非公開では必須になる(ArticlePostType $postType, array $contents, array $errors): void
    {
        $this->actingAs($this->user);
        $article = [
            ...$this->createArticle(),
            'post_type' => $postType->value,
            'contents' => $contents,
            'published_at' => now()->addDay()->toDateTimeString(),
        ];

        foreach ([ArticleStatus::Publish, ArticleStatus::Reservation, ArticleStatus::Private] as $status) {
            $this->postJson('/api/v2/articles', ['article' => [...$article, 'status' => $status->value]])
                ->assertUnprocessable()->assertJsonValidationErrors($errors);
        }

        $id = $this->postJson('/api/v2/articles', ['article' => [...$article, 'status' => ArticleStatus::Draft->value]])
            ->assertOk()->json('article_id');

        $draft = Article::findOrFail($id);
        $this->assertSame(ArticleStatus::Draft, $draft->status);
        $this->get(route('mypage.articles.edit', $draft))->assertOk();
        $this->get(route('mypage.articles.index'))->assertOk();

        $this->postJson('/api/v2/articles/'.$id, ['article' => [...$article, 'id' => $id, 'status' => ArticleStatus::Publish->value]])
            ->assertUnprocessable()->assertJsonValidationErrors($errors);
        $this->postJson('/api/v2/articles/'.$id, ['article' => [...$article, 'id' => $id, 'status' => ArticleStatus::Trash->value]])
            ->assertOk();
    }

    public static function incompleteContents(): \Generator
    {
        yield 'アドオン投稿' => [
            ArticlePostType::AddonPost,
            ['thumbnail' => null, 'file' => null, 'description' => null],
            ['article.contents.file', 'article.contents.description'],
        ];
        yield 'アドオン紹介' => [
            ArticlePostType::AddonIntroduction,
            ['thumbnail' => null, 'author' => '', 'link' => '', 'description' => ''],
            ['article.contents.author', 'article.contents.link', 'article.contents.description'],
        ];
        yield '一般記事のセクションが無い' => [
            ArticlePostType::Page,
            ['thumbnail' => null, 'sections' => []],
            ['article.contents.sections'],
        ];
        yield '一般記事のセクションが空' => [
            ArticlePostType::Page,
            ['thumbnail' => null, 'sections' => [
                ['type' => 'text', 'text' => ''], ['type' => 'caption', 'caption' => ''],
                ['type' => 'url', 'url' => ''], ['type' => 'image', 'id' => null],
            ]],
            ['article.contents.sections.0.text', 'article.contents.sections.3.id'],
        ];
        yield 'マークダウン' => [
            ArticlePostType::Markdown,
            ['thumbnail' => null, 'markdown' => ''],
            ['article.contents.markdown'],
        ];
    }

    public function test_下書きでも入力した値の形式は確かめる(): void
    {
        $article = $this->createArticle();
        $article['status'] = ArticleStatus::Draft->value;
        $article['contents']['link'] = 'not_url';

        $this->actingAs($this->user)->postJson('/api/v2/articles', ['article' => $article])
            ->assertUnprocessable()->assertJsonValidationErrors('article.contents.link');
    }

    private function createArticle(): array
    {
        return [
            'post_type' => ArticlePostType::AddonIntroduction->value,
            'status' => ArticleStatus::Publish->value,
            'title' => 'test title ',
            'slug' => 'test-slug',
            'contents' => [
                'thumbnail' => null,
                'author' => 'test author',
                'link' => 'http://example.com',
                'description' => 'test description',
                'thanks' => 'test thanks',
                'license' => 'test license',
                'agreement' => true,
            ],
            'tags' => [],
            'categories' => [],
            'articles' => [],
            'published_at' => null,
        ];
    }
}
