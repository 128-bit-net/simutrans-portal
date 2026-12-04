<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Purge;

use App\Actions\Purge\PurgeUser;
use App\Models\Article;
use App\Models\Attachment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\TestCase;

class PurgeUserTest extends TestCase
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
     * 外部キーを止めた場合は CASCADE も働かないので、子テーブルを明示的に消していることを確かめられる
     * （本番には CASCADE が付いていないテーブルがある）
     *
     * @return array<string, array{bool}>
     */
    public static function foreignKeyModes(): array
    {
        return [
            '外部キーあり（消す順番が正しい）' => [true],
            '外部キーなし（CASCADE に頼っていない）' => [false],
        ];
    }

    #[DataProvider('foreignKeyModes')]
    public function test_ユーザーと紐づくデータとファイルを全部消し、他のユーザーのものは残す(bool $foreignKeyChecks): void
    {
        $target = $this->createUserWithData();
        $control = $this->createUserWithData();
        [$targetLive] = $target['articles'];
        [$controlLive, $controlTrashed] = $control['articles'];

        // 関連記事・マイリストは他のユーザーとの間でつながる
        $this->relateArticles($targetLive, $controlLive);
        $this->relateArticles($controlLive, $targetLive);
        $this->relateArticles($controlLive, $controlTrashed);
        DB::table('mylist_items')->insert(['list_id' => $control['mylist']->id, 'article_id' => $targetLive->id, 'position' => 2]);
        DB::table('mylist_items')->insert(['list_id' => $target['mylist']->id, 'article_id' => $controlLive->id, 'position' => 2]);

        // 論理削除済みの被招待者も招待元を外す
        $trashedInvitee = User::factory()->create(['invited_by' => $target['user']->id]);
        $trashedInvitee->delete();

        $target['user']->delete();
        $targetArticleIds = array_map(fn (Article $article): int => $article->id, $target['articles']);
        $controlArticleIds = array_map(fn (Article $article): int => $article->id, $control['articles']);
        $controlArticleCounts = $this->countArticleRows($controlArticleIds);

        if (! $foreignKeyChecks) {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
        }

        try {
            $result = app(PurgeUser::class)(User::withTrashed()->findOrFail($target['user']->id), fn (): bool => true);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->assertTrue($result->completed);
        $this->assertSame($targetArticleIds, $result->articleIds);
        $this->assertSame([$target['invitee']->id, $trashedInvitee->id], $result->inviteeIds);

        // 対象: 行もファイルも残らない
        $this->assertDatabaseMissing('users', ['id' => $target['user']->id]);
        $targetArticleCounts = $this->countArticleRows($targetArticleIds);
        $this->assertSame(array_fill_keys(array_keys($targetArticleCounts), 0), $targetArticleCounts);
        foreach ($this->countUserRows($target['user']) as $table => $count) {
            $this->assertSame(0, $count, $table.' が残っている');
        }

        foreach ($target['attachments'] as $attachment) {
            $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
            $this->assertDatabaseMissing('file_infos', ['attachment_id' => $attachment->id]);
        }

        foreach ($target['files'] as $file) {
            Storage::disk('public')->assertMissing($file);
        }

        Storage::disk('public')->assertMissing('user/'.$target['user']->id);
        foreach ($target['localFiles'] as $file) {
            Storage::disk('local')->assertMissing($file);
        }

        $this->assertNull(DB::table('users')->where('id', $target['invitee']->id)->value('invited_by'));
        $this->assertNull(DB::table('users')->where('id', $trashedInvitee->id)->value('invited_by'));
        $this->assertDatabaseHas('tags', ['id' => $target['tag']->id, 'created_by' => null, 'last_modified_by' => null]);

        // 対照: 対象の記事とのつながり（関連記事・マイリスト）だけが消え、ほかは全部残る
        $controlArticleCounts['articlables']--;
        $controlArticleCounts['articlables(articlable_id)']--;
        $controlArticleCounts['mylist_items']--;
        $this->assertSame($controlArticleCounts, $this->countArticleRows($controlArticleIds));
        $this->assertDatabaseHas('mylist_items', ['list_id' => $control['mylist']->id, 'article_id' => $controlLive->id]);
        $this->assertDatabaseMissing('mylist_items', ['list_id' => $control['mylist']->id, 'article_id' => $targetLive->id]);
        foreach ($this->countUserRows($control['user']) as $table => $count) {
            $this->assertGreaterThan(0, $count, $table.' が消えている');
        }

        foreach ($control['attachments'] as $attachment) {
            $this->assertDatabaseHas('file_infos', ['attachment_id' => $attachment->id]);
        }

        foreach ($control['files'] as $file) {
            Storage::disk('public')->assertExists($file);
        }

        foreach ($control['localFiles'] as $file) {
            Storage::disk('local')->assertExists($file);
        }

        $this->assertDatabaseHas('users', ['id' => $control['invitee']->id, 'invited_by' => $control['user']->id]);
        $this->assertDatabaseHas('tags', ['id' => $control['tag']->id, 'created_by' => $control['user']->id]);
    }

    public function test_論理削除されていないユーザーは消さない(): void
    {
        $user = User::factory()->create();

        try {
            app(PurgeUser::class)($user, fn (): bool => true);
            $this->fail('例外になるはず');
        } catch (LogicException) {
            $this->assertDatabaseHas('users', ['id' => $user->id]);
        }
    }

    public function test_他のユーザーの記事に添付が付いているユーザーは消さない(): void
    {
        $user = User::factory()->create();
        $othersArticle = Article::factory()->publish()->create();
        $attachment = Attachment::factory()->create([
            'user_id' => $user->id,
            'attachmentable_type' => $othersArticle->getMorphClass(),
            'attachmentable_id' => $othersArticle->id,
        ]);
        $user->delete();

        try {
            app(PurgeUser::class)($user, fn (): bool => true);
            $this->fail('例外になるはず');
        } catch (LogicException) {
            $this->assertDatabaseHas('users', ['id' => $user->id]);
            $this->assertDatabaseHas('attachments', ['id' => $attachment->id]);
        }
    }

    public function test_時間切れなら途中で止め、次の実行で続きから消す(): void
    {
        $target = $this->createUserWithData();
        $target['user']->delete();
        $user = User::withTrashed()->findOrFail($target['user']->id);
        [$first, $second] = $target['articles'];

        $calls = 0;
        $result = app(PurgeUser::class)($user, function () use (&$calls): bool {
            return ++$calls <= 1;
        });

        $this->assertFalse($result->completed);
        $this->assertSame([$first->id], $result->articleIds);
        $this->assertDatabaseMissing('articles', ['id' => $first->id]);
        $this->assertDatabaseHas('articles', ['id' => $second->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);

        $result = app(PurgeUser::class)($user, fn (): bool => true);

        $this->assertTrue($result->completed);
        $this->assertSame([$second->id], $result->articleIds);
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    /**
     * @return array<string, int>
     */
    private function countUserRows(User $user): array
    {
        $counts = [];
        foreach (['articles', 'attachments', 'sessions', 'redirects', 'mylists', 'login_histories', 'profiles', 'view_counts', 'conversion_counts', 'article_closure_batches'] as $table) {
            $counts[$table] = DB::table($table)->where('user_id', $user->id)->count();
        }

        $counts['personal_access_tokens'] = DB::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)->count();
        $counts['password_resets'] = DB::table('password_resets')->where('email', $user->email)->count();
        $counts['mylist_items'] = DB::table('mylist_items')->whereIn('list_id', DB::table('mylists')->where('user_id', $user->id)->select('id'))->count();
        $counts['article_closure_items'] = DB::table('article_closure_items')->whereIn('batch_id', DB::table('article_closure_batches')->where('user_id', $user->id)->select('id'))->count();

        return $counts;
    }
}
