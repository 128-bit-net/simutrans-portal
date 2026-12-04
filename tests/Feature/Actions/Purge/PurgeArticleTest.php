<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Purge;

use App\Actions\Purge\PurgeArticle;
use App\Models\Article;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Feature\TestCase;

class PurgeArticleTest extends TestCase
{
    use BuildsPurgeFixtures;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
    }

    public function test_論理削除済みの記事を紐づくデータとファイルごと消し、同じユーザーの他の記事は残す(): void
    {
        $data = $this->createUserWithData();
        [$live, $trashed] = $data['articles'];
        $this->relateArticles($live, $trashed);
        $liveCounts = $this->countArticleRows([$live->id]);
        [$liveAttachment, $trashedAttachment] = $data['attachments'];

        app(PurgeArticle::class)(Article::withTrashed()->findOrFail($trashed->id));

        $trashedCounts = $this->countArticleRows([$trashed->id]);
        $this->assertSame(array_fill_keys(array_keys($trashedCounts), 0), $trashedCounts);
        Storage::disk('public')->assertMissing($trashedAttachment->path);
        Storage::disk('public')->assertMissing((string) $trashedAttachment->thumbnail_path);
        $this->assertDatabaseMissing('file_infos', ['attachment_id' => $trashedAttachment->id]);

        // 残る記事の関連記事から、消した記事だけが外れる
        $liveCounts['articlables']--;
        $this->assertSame($liveCounts, $this->countArticleRows([$live->id]));
        Storage::disk('public')->assertExists($liveAttachment->path);
        Storage::disk('public')->assertExists((string) $liveAttachment->thumbnail_path);
        $this->assertDatabaseHas('users', ['id' => $data['user']->id]);
    }

    public function test_論理削除されていない記事は消さない(): void
    {
        $article = Article::factory()->publish()->create();

        try {
            app(PurgeArticle::class)($article);
            $this->fail('例外になるはず');
        } catch (LogicException) {
            $this->assertDatabaseHas('articles', ['id' => $article->id]);
        }
    }
}
