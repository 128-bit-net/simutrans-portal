<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Models\Article;
use App\Models\Attachment;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\TestCase;

class PurgeDeletedDataCommandTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        config([
            'purge.enabled' => true,
            'purge.grace_days' => 90,
            'purge.max_users_per_run' => 10,
            'purge.max_articles_per_run' => 50,
            'purge.time_budget_seconds' => 20,
        ]);
    }

    public function test_猶予期間を過ぎたユーザーと記事だけを消す(): void
    {
        $expiredUser = $this->createTrashedUser(91);
        $waitingUser = $this->createTrashedUser(89);
        $owner = User::factory()->create();
        $expiredArticle = $this->createTrashedArticle($owner, 91);
        $waitingArticle = $this->createTrashedArticle($owner, 89);
        $liveArticle = Article::factory()->publish()->create(['user_id' => $owner->id]);

        $this->artisan('app:purge-deleted-data')
            ->expectsOutputToContain('物理削除: ユーザー1件（途中まで0件）・記事1件（ユーザーの記事を除く）・失敗0件')
            ->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $expiredUser->id]);
        $this->assertDatabaseHas('users', ['id' => $waitingUser->id]);
        $this->assertDatabaseMissing('articles', ['id' => $expiredArticle->id]);
        $this->assertDatabaseHas('articles', ['id' => $waitingArticle->id]);
        $this->assertDatabaseHas('articles', ['id' => $liveArticle->id]);
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
    }

    public function test_監査ログには_i_dだけを1行で残す(): void
    {
        $user = $this->createTrashedUser(91);
        $article = $this->createTrashedArticle(User::factory()->create(), 91);

        Log::shouldReceive('channel')->once()->with('audit')->andReturnSelf();
        Log::shouldReceive('info')->once()->with('論理削除済みデータの物理削除', [
            'userIds' => [$user->id],
            'partialUserIds' => [],
            'userArticleIds' => [],
            'articleIds' => [$article->id],
            'inviteeIds' => [],
            'failures' => [],
        ]);

        $this->artisan('app:purge-deleted-data')->assertSuccessful();
    }

    public function test_dry_runは対象を表示するだけで消さない(): void
    {
        $user = $this->createTrashedUser(91);
        $article = $this->createTrashedArticle(User::factory()->create(), 91);

        $this->artisan('app:purge-deleted-data', ['--dry-run' => true])
            ->expectsTable(['user_id', 'deleted_at', '記事数'], [[$user->id, $user->deleted_at?->toDateTimeString(), 0]])
            ->expectsTable(['article_id', 'user_id', 'deleted_at'], [[$article->id, $article->user_id, $article->deleted_at?->toDateTimeString()]])
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('articles', ['id' => $article->id]);
    }

    public function test_無効にしていれば消さない(): void
    {
        config(['purge.enabled' => false]);
        $user = $this->createTrashedUser(91);

        $this->artisan('app:purge-deleted-data')
            ->expectsOutputToContain('物理削除は無効です')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_猶予期間が短すぎる設定では何も消さずに失敗する(): void
    {
        config(['purge.grace_days' => 29]);
        $user = $this->createTrashedUser(91);

        $this->artisan('app:purge-deleted-data')
            ->expectsOutputToContain('猶予期間が短すぎます')
            ->assertFailed();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_時間切れなら新しい対象に手を付けない(): void
    {
        config(['purge.time_budget_seconds' => 0]);
        $user = $this->createTrashedUser(91);
        $article = $this->createTrashedArticle(User::factory()->create(), 91);

        $this->artisan('app:purge-deleted-data')->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('articles', ['id' => $article->id]);
    }

    public function test_1回に消す件数には上限がある(): void
    {
        config(['purge.max_users_per_run' => 1, 'purge.max_articles_per_run' => 1]);
        $older = $this->createTrashedUser(200);
        $newer = $this->createTrashedUser(100);
        $owner = User::factory()->create();
        $olderArticle = $this->createTrashedArticle($owner, 200);
        $newerArticle = $this->createTrashedArticle($owner, 100);

        $this->artisan('app:purge-deleted-data')->assertSuccessful();

        $this->assertDatabaseMissing('users', ['id' => $older->id]);
        $this->assertDatabaseHas('users', ['id' => $newer->id]);
        $this->assertDatabaseMissing('articles', ['id' => $olderArticle->id]);
        $this->assertDatabaseHas('articles', ['id' => $newerArticle->id]);
    }

    public function test_他のユーザーの記事に添付が付いているユーザーは飛ばし、他のユーザーは消す(): void
    {
        $blocked = $this->createTrashedUser(200);
        $othersArticle = Article::factory()->publish()->create();
        Attachment::factory()->create([
            'user_id' => $blocked->id,
            'attachmentable_type' => $othersArticle->getMorphClass(),
            'attachmentable_id' => $othersArticle->id,
        ]);
        $purgeable = $this->createTrashedUser(100);

        $this->artisan('app:purge-deleted-data')
            ->expectsOutputToContain('添付が付いているため消せないユーザー: '.$blocked->id)
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $blocked->id]);
        $this->assertDatabaseMissing('users', ['id' => $purgeable->id]);
    }

    public function test_毎時14分に重複なしで実行する(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains($event->command ?? '', 'app:purge-deleted-data'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('14 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(30, $event->expiresAt);
        $this->assertTrue($event->runInBackground);
    }

    private function createTrashedUser(int $daysAgo): User
    {
        $user = User::factory()->create();
        $user->delete();
        DB::table('users')->where('id', $user->id)->update(['deleted_at' => now()->subDays($daysAgo)]);

        return User::withTrashed()->findOrFail($user->id);
    }

    private function createTrashedArticle(User $owner, int $daysAgo): Article
    {
        $article = Article::factory()->publish()->create(['user_id' => $owner->id]);
        $article->delete();
        DB::table('articles')->where('id', $article->id)->update(['deleted_at' => now()->subDays($daysAgo)]);

        return Article::withTrashed()->findOrFail($article->id);
    }
}
