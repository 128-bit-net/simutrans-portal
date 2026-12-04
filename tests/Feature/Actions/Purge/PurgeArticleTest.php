<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Purge;

use App\Actions\Purge\PurgeArticle;
use App\Models\Article;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->shiftIds();
    }

    /**
     * 本番の view_counts などには CASCADE が無いので、外部キーを止めても子テーブルが残らないことを確かめる
     *
     * @return array<string, array{bool}>
     */
    public static function foreignKeyModes(): array
    {
        return [
            '外部キーあり' => [true],
            '外部キーなし（CASCADE に頼っていない）' => [false],
        ];
    }

    #[DataProvider('foreignKeyModes')]
    public function test_論理削除済みの記事を紐づくデータとファイルごと消し、同じユーザーの他の記事は残す(bool $foreignKeyChecks): void
    {
        $data = $this->createUserWithData();
        [$live, $trashed] = $data['articles'];
        $this->relateArticles($live, $trashed);
        $liveCounts = $this->countArticleRows([$live->id]);
        [$liveAttachment, $trashedAttachment] = $data['attachments'];

        if (! $foreignKeyChecks) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
        }

        try {
            app(PurgeArticle::class)(Article::withTrashed()->findOrFail($trashed->id));
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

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

    public function test_他の記事が使っている添付は消さず、使っている記事に付け替える(): void
    {
        $data = $this->createUserWithData();
        [$live, $trashed] = $data['articles'];
        $trashedAttachment = $data['attachments'][1];
        // 添付は論理削除した記事に付いているが、残る記事が配布ファイルとして使っている
        DB::table('articles')->where('id', $live->id)->update(['contents' => json_encode(['file' => $trashedAttachment->id, 'thumbnail' => 0])]);

        app(PurgeArticle::class)(Article::withTrashed()->findOrFail($trashed->id));

        $this->assertDatabaseMissing('articles', ['id' => $trashed->id]);
        $this->assertDatabaseHas('attachments', [
            'id' => $trashedAttachment->id,
            'attachmentable_type' => $live->getMorphClass(),
            'attachmentable_id' => $live->id,
        ]);
        $this->assertDatabaseHas('file_infos', ['attachment_id' => $trashedAttachment->id]);
        Storage::disk('public')->assertExists($trashedAttachment->path);
    }

    public function test_プロフィール画像として使っている添付は消さず、プロフィールに付け替える(): void
    {
        $data = $this->createUserWithData();
        $trashed = $data['articles'][1];
        $trashedAttachment = $data['attachments'][1];
        $profile = $data['user']->profile;
        DB::table('profiles')->where('id', $profile->id)->update(['data' => json_encode(['avatar' => (string) $trashedAttachment->id])]);

        app(PurgeArticle::class)(Article::withTrashed()->findOrFail($trashed->id));

        $this->assertDatabaseHas('attachments', [
            'id' => $trashedAttachment->id,
            'attachmentable_type' => $profile->getMorphClass(),
            'attachmentable_id' => $profile->id,
        ]);
        Storage::disk('public')->assertExists($trashedAttachment->path);
    }

    public function test_付け替え先は論理削除済みの記事よりプロフィールを先にする(): void
    {
        $data = $this->createUserWithData();
        [, $trashed] = $data['articles'];
        $trashedAttachment = $data['attachments'][1];
        $otherTrashed = Article::factory()->publish()->create(['user_id' => $data['user']->id]);
        $otherTrashed->delete();
        DB::table('articles')->where('id', $otherTrashed->id)->update(['contents' => json_encode(['thumbnail' => $trashedAttachment->id])]);
        $profile = $data['user']->profile;
        DB::table('profiles')->where('id', $profile->id)->update(['data' => json_encode(['avatar' => $trashedAttachment->id])]);

        app(PurgeArticle::class)(Article::withTrashed()->findOrFail($trashed->id));

        $this->assertDatabaseHas('attachments', [
            'id' => $trashedAttachment->id,
            'attachmentable_type' => $profile->getMorphClass(),
            'attachmentable_id' => $profile->id,
        ]);
    }

    public function test_番号の一部が一致するだけの記事は使っているとみなさない(): void
    {
        $data = $this->createUserWithData();
        [$live, $trashed] = $data['articles'];
        $trashedAttachment = $data['attachments'][1];
        DB::table('articles')->where('id', $live->id)->update(['contents' => json_encode(['file' => (int) ($trashedAttachment->id.'0'), 'description' => 'id '.$trashedAttachment->id])]);

        app(PurgeArticle::class)(Article::withTrashed()->findOrFail($trashed->id));

        $this->assertDatabaseMissing('attachments', ['id' => $trashedAttachment->id]);
        Storage::disk('public')->assertMissing($trashedAttachment->path);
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
