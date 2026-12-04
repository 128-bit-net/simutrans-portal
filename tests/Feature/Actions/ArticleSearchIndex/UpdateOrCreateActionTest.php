<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\ArticleSearchIndex;

use App\Actions\ArticleSearchIndex\UpdateOrCreateAction;
use App\Models\Article;
use App\Models\Article\ArticleSearchIndex;
use App\Models\Attachment;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\TestCase;

class UpdateOrCreateActionTest extends TestCase
{
    public function test_全添付の解析結果が索引に入る(): void
    {
        $article = Article::factory()->create(['title' => 'title_marker']);
        $this->attach($article, ['readmes' => ['a.zip' => ['readme.txt' => 'first_readme']]]);
        $this->attach($article, ['dats' => ['b.zip' => ['second_dat']]]);

        app(UpdateOrCreateAction::class)($article->id);

        $text = $this->indexText($article);
        $this->assertStringContainsString('title_marker', $text);
        $this->assertStringContainsString('first_readme', $text);
        $this->assertStringContainsString('second_dat', $text);
    }

    /**
     * @return array<string,array{bool}>
     */
    public static function attachmentOrders(): array
    {
        return [
            'zipが先' => [true],
            '画像が先' => [false],
        ];
    }

    #[DataProvider('attachmentOrders')]
    public function test_解析結果の無い添付が混ざっても解析結果が残る(bool $zipFirst): void
    {
        $article = Article::factory()->create();
        $zip = ['readmes' => ['a.zip' => ['readme.txt' => 'zip_readme']]];
        $this->attach($article, $zipFirst ? $zip : null);
        $this->attach($article, $zipFirst ? null : $zip);

        app(UpdateOrCreateAction::class)($article->id);

        $this->assertStringContainsString('zip_readme', $this->indexText($article));
    }

    public function test_添付が無い記事はタイトルと本文が索引に入る(): void
    {
        $article = Article::factory()->create([
            'title' => 'title_marker',
            'contents' => ['description' => 'contents_marker'],
        ]);

        app(UpdateOrCreateAction::class)($article->id);

        $text = $this->indexText($article);
        $this->assertStringContainsString('title_marker', $text);
        $this->assertStringContainsString('contents_marker', $text);
    }

    public function test_大きな解析結果が途中で切れない(): void
    {
        $article = Article::factory()->create();
        $this->attach($article, ['readmes' => [str_repeat('a', 100_000).'first_tail']]);
        $this->attach($article, ['readmes' => [str_repeat('b', 100_000).'second_tail']]);

        app(UpdateOrCreateAction::class)($article->id);

        $text = $this->indexText($article);
        $this->assertStringContainsString('first_tail', $text);
        $this->assertStringContainsString('second_tail', $text);
    }

    public function test_作り直すと外れた添付の解析結果は消える(): void
    {
        $article = Article::factory()->create();
        $this->attach($article, ['dats' => ['kept_dat']]);
        $removed = $this->attach($article, ['dats' => ['removed_dat']]);
        app(UpdateOrCreateAction::class)($article->id);

        $removed->fileInfo()->delete();
        app(UpdateOrCreateAction::class)($article->id);

        $this->assertSame(1, ArticleSearchIndex::query()->where('article_id', $article->id)->count());
        $text = $this->indexText($article);
        $this->assertStringContainsString('kept_dat', $text);
        $this->assertStringNotContainsString('removed_dat', $text);
    }

    /**
     * @param  array<string,mixed>|null  $data  解析結果。nullは解析結果の無い添付（画像など）
     */
    private function attach(Article $article, ?array $data): Attachment
    {
        $attachment = Attachment::factory()->create([
            'user_id' => $article->user_id,
            'attachmentable_id' => $article->id,
            'attachmentable_type' => Article::class,
        ]);

        if ($data !== null) {
            $attachment->fileInfo()->create(['data' => $data]);
        }

        return $attachment;
    }

    private function indexText(Article $article): string
    {
        return (string) ArticleSearchIndex::query()->where('article_id', $article->id)->value('text');
    }
}
