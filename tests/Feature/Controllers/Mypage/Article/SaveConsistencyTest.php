<?php

declare(strict_types=1);

namespace Tests\Feature\Controllers\Mypage\Article;

use App\Enums\ArticleStatus;
use App\Events\Article\ArticleUpdated;
use App\Models\Article;
use App\Models\Category;
use App\Models\Redirect;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\TestCase;

/**
 * 記事の保存 API を、検証から DB への保存まで通して確かめる。
 */
class SaveConsistencyTest extends TestCase
{
    private User $user;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_一般ユーザーは管理者専用カテゴリを付けて投稿できない(): void
    {
        $category = $this->announceCategory();

        $this->store($this->user, ['categories' => [$category->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('article.categories.0');
    }

    public function test_一般ユーザーは管理者専用カテゴリを後から付けられない(): void
    {
        $article = $this->publishedArticle();

        $this->update($article, ['categories' => [$this->announceCategory()->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('article.categories.0');
    }

    public function test_管理者は管理者専用カテゴリを付けて投稿できる(): void
    {
        $category = $this->announceCategory();

        $response = $this->store(User::factory()->admin()->create(), ['categories' => [$category->id]])->assertOk();

        $article = Article::findOrFail($response->json('article_id'));
        $this->assertSame([$category->id], $article->categories->pluck('id')->all());
    }

    public function test_付与済みの管理者専用カテゴリは一般ユーザーの編集を妨げない(): void
    {
        $category = $this->announceCategory();
        $article = $this->publishedArticle();
        $article->categories()->attach($category);

        $this->update($article, ['categories' => [$category->id]])->assertOk();

        $this->assertSame([$category->id], $article->fresh()?->categories->pluck('id')->all());
    }

    #[TestWith([ArticleStatus::Draft])]
    #[TestWith([ArticleStatus::Private])]
    #[TestWith([ArticleStatus::Reservation])]
    #[TestWith([ArticleStatus::Trash])]
    public function test_付与済みの関連記事が公開中でなくなっても保存でき関連が残る(ArticleStatus $status): void
    {
        $related = Article::factory()->markdown()->publish()->create();
        $article = $this->publishedArticle();
        $this->update($article, ['articles' => [$related->id]])->assertOk();
        $related->update(['status' => $status]);

        $this->update($article, ['articles' => [$related->id]])->assertOk();
        $this->assertSame([$related->id], $article->fresh()?->articles->pluck('id')->all());

        $this->update($article, ['articles' => []])->assertOk();
        $this->assertSame([], $article->fresh()?->articles->pluck('id')->all());
    }

    #[TestWith([ArticleStatus::Draft])]
    #[TestWith([ArticleStatus::Private])]
    #[TestWith([ArticleStatus::Reservation])]
    #[TestWith([ArticleStatus::Trash])]
    public function test_公開中でない記事は新しく関連記事に加えられない(ArticleStatus $status): void
    {
        $attached = Article::factory()->markdown()->draft()->create();
        $related = Article::factory()->markdown()->publish()->create(['status' => $status]);
        $article = $this->publishedArticle();
        $article->articles()->attach($attached);
        // ほかの記事に付いていても、この記事に付いていなければ認めない
        $this->publishedArticle()->articles()->attach($related);

        $this->update($article, ['articles' => [$attached->id, $related->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('article.articles.1')
            ->assertJsonMissingValidationErrors('article.articles.0');

        $this->store($this->user, ['articles' => [$related->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('article.articles.0');
    }

    public function test_公開中の記事を予約にすると指定した日時で予約される(): void
    {
        $article = $this->publishedArticle(['published_at' => now()->subYear()]);
        $reservedAt = now()->addDays(3)->startOfMinute();

        $this->update($article, [
            'status' => ArticleStatus::Reservation->value,
            'published_at' => $reservedAt->format('Y-m-d\TH:i'),
        ])->assertOk();

        $this->assertSame($reservedAt->toDateTimeString(), $article->fresh()?->published_at?->toDateTimeString());

        $this->artisan('article:publish-reservation');
        $this->assertSame(ArticleStatus::Reservation, $article->fresh()?->status);
    }

    #[TestWith([ArticleStatus::Draft])]
    #[TestWith([ArticleStatus::Private])]
    #[TestWith([ArticleStatus::Publish])]
    public function test_公開歴のある記事の予約をやめると元の公開日時に戻る(ArticleStatus $status): void
    {
        $publishedAt = now()->subYear()->startOfSecond();
        $article = $this->publishedArticle(['published_at' => $publishedAt]);

        // 予約の日時を選び直しても、控えた公開日時を上書きしない
        $this->reserve($article)->assertOk();
        $this->reserve($article)->assertOk();
        $this->update($article, ['status' => $status->value])->assertOk();

        $article->refresh();
        $this->assertSame($publishedAt->toDateTimeString(), $article->published_at?->toDateTimeString());
        $this->assertNull($article->original_published_at);
    }

    public function test_公開歴の無い記事の予約をやめると公開日時は空になる(): void
    {
        $article = $this->publishedArticle(['status' => ArticleStatus::Draft, 'published_at' => null]);

        $this->reserve($article)->assertOk();
        $this->update($article, ['status' => ArticleStatus::Draft->value])->assertOk();

        $this->assertNull($article->fresh()?->published_at);
    }

    public function test_予約した記事をすぐ公開すると新規の公開として通知する(): void
    {
        Event::fake([ArticleUpdated::class]);
        $article = $this->publishedArticle(['status' => ArticleStatus::Draft, 'published_at' => null]);

        $this->reserve($article)->assertOk();
        $this->update($article, [], ['should_notify' => true])->assertOk();

        Event::assertDispatched(ArticleUpdated::class, fn (ArticleUpdated $event): bool => $event->article->is_publish && $event->shouldNotify && $event->notYetPublished);
        $this->assertFalse($article->fresh()?->notify_on_publish);
    }

    public function test_予約の通知の希望を保存し編集画面に渡す(): void
    {
        $reserved = ['status' => ArticleStatus::Reservation->value, 'published_at' => now()->addDays(3)->format('Y-m-d\TH:i')];
        $id = $this->actingAs($this->user)->postJson('/api/v2/articles', [
            'article' => $this->payload($reserved), 'should_notify' => true,
        ])->assertOk()->json('article_id');
        $article = Article::findOrFail($id);
        $this->assertTrue($article->notify_on_publish);
        $this->get(route('mypage.articles.edit', $article))->assertOk()->assertSee('"notify_on_publish":true', false);

        $this->update($article, $reserved, ['should_notify' => false])->assertOk();
        $this->assertFalse($article->fresh()?->notify_on_publish);
    }

    public function test_公開歴のある記事を公開に戻しても公開日時は変わらない(): void
    {
        $publishedAt = now()->subYear()->startOfSecond();
        $article = $this->publishedArticle(['status' => ArticleStatus::Private, 'published_at' => $publishedAt]);

        $this->update($article)->assertOk();

        $this->assertSame($publishedAt->toDateTimeString(), $article->fresh()?->published_at?->toDateTimeString());
    }

    public function test_日時の無い予約は受け付けない(): void
    {
        $this->store($this->user, ['status' => ArticleStatus::Reservation->value, 'published_at' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['article.published_at' => '公開状態が予約の場合']);

        $this->update($this->publishedArticle(), ['status' => ArticleStatus::Reservation->value])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('article.published_at');
    }

    public function test_削除済みの自分の記事と同じ記事_ur_lは検証で止まる(): void
    {
        $this->publishedArticle(['slug' => 'deleted-slug'])->delete();

        $this->store($this->user, ['slug' => 'deleted-slug'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['article.slug' => '削除した記事']);
    }

    public function test_削除済みの他人の記事と同じ記事_ur_lは使える(): void
    {
        Article::factory()->markdown()->publish()->create(['slug' => 'deleted-slug'])->delete();

        $this->store($this->user, ['slug' => 'deleted-slug'])->assertOk();
    }

    public function test_他の記事の_i_dを送っても重複の検証を避けられない(): void
    {
        $other = $this->publishedArticle(['title' => 'other title', 'slug' => 'other-slug']);
        $article = $this->publishedArticle();

        $this->update($article, ['id' => $other->id, 'title' => 'other title', 'slug' => 'other-slug'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['article.title', 'article.slug']);
    }

    public function test_記事_ur_lを行き来させても転送先は今の_ur_lになる(): void
    {
        $article = $this->publishedArticle(['slug' => 'slug-a']);

        foreach (['slug-b', 'slug-a', 'slug-b'] as $slug) {
            $this->update($article, ['slug' => $slug], ['follow_redirect' => true])->assertOk();
        }

        $redirects = Redirect::where('user_id', $this->user->id)->get();
        $this->assertCount(1, $redirects);
        $this->assertStringEndsWith('/slug-a', $redirects[0]->from);
        $this->assertStringEndsWith('/slug-b', $redirects[0]->to);
    }

    public function test_元の_ur_lへのアクセスはクエリが付いていても転送し覚えさせない(): void
    {
        $article = $this->publishedArticle(['slug' => 'slug-a']);
        $this->update($article, ['slug' => 'slug-b'], ['follow_redirect' => true])->assertOk();

        $path = '/users/'.($this->user->nickname ?? $this->user->id);
        $response = $this->get($path.'/slug-a?utm_source=x');

        $response->assertMovedPermanently()->assertRedirect($path.'/slug-b');
        $this->assertStringContainsString('no-cache', (string) $response->headers->get('Cache-Control'));
    }

    public function test_変換後に列の長さを超える記事_ur_lは検証で止まる(): void
    {
        // 日本語は 1 文字が 9 文字になる（28 文字で 252、29 文字で 261）
        $this->store($this->user, ['slug' => str_repeat('あ', 28)])->assertOk();
        $this->store($this->user, ['slug' => str_repeat('あ', 29)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('article.slug');
    }

    public function test_転送の_ur_lが長すぎるときは保存せず理由を返す(): void
    {
        $article = $this->publishedArticle(['slug' => 'slug-a']);

        $this->update($article, ['slug' => str_repeat('a', 255)], ['follow_redirect' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['article.slug' => '記事URLが長すぎて']);

        $this->assertSame('slug-a', $article->fresh()?->slug);
    }

    private function reserve(Article $article): TestResponse
    {
        return $this->update($article, [
            'status' => ArticleStatus::Reservation->value,
            'published_at' => now()->addDays(3)->format('Y-m-d\TH:i'),
        ]);
    }

    private function announceCategory(): Category
    {
        return Category::where('slug', 'announce')->where('need_admin', true)->firstOrFail();
    }

    /**
     * @param  array<string,mixed>  $attributes
     */
    private function publishedArticle(array $attributes = []): Article
    {
        return Article::factory()->for($this->user)->markdown()->publish()->create($attributes);
    }

    /**
     * @param  array<string,mixed>  $article
     */
    private function store(User $user, array $article): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v2/articles', ['article' => $this->payload($article)]);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @param  array<string,mixed>  $options
     */
    private function update(Article $article, array $overrides = [], array $options = []): TestResponse
    {
        return $this->actingAs($this->user)->postJson('/api/v2/articles/'.$article->id, [
            'article' => $this->payload(['id' => $article->id, ...$overrides]),
            ...$options,
        ]);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function payload(array $overrides): array
    {
        return [
            'post_type' => 'markdown',
            'status' => ArticleStatus::Publish->value,
            'title' => uniqid('title-'),
            'slug' => uniqid('slug-'),
            'contents' => ['markdown' => 'text', 'thumbnail' => null],
            'categories' => [],
            'articles' => [],
            ...$overrides,
        ];
    }
}
