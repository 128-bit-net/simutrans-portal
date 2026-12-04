<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Models\Article;
use App\Models\Attachment;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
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

    public function test_監査ログには番号だけをユーザーごとと記事でまとめて残す(): void
    {
        $user = $this->createTrashedUser(91);
        $userArticle = Article::factory()->publish()->create(['user_id' => $user->id]);
        $article = $this->createTrashedArticle(User::factory()->create(), 91);

        Log::shouldReceive('channel')->twice()->with('audit')->andReturnSelf();
        Log::shouldReceive('info')->once()->with('論理削除済みユーザーの物理削除', [
            'userId' => $user->id,
            'completed' => true,
            'articleIds' => [$userArticle->id],
            'inviteeIds' => [],
            'failure' => null,
        ]);
        Log::shouldReceive('info')->once()->with('論理削除済み記事の物理削除', [
            'articleIds' => [$article->id],
            'failures' => [],
        ]);

        $this->artisan('app:purge-deleted-data')->assertSuccessful();
    }

    public function test_失敗した対象は残して次の対象へ進み、失敗で終わる(): void
    {
        $owner = User::factory()->create();
        $failing = $this->createTrashedArticle($owner, 200);
        Attachment::factory()->create([
            'user_id' => $owner->id,
            'attachmentable_type' => $failing->getMorphClass(),
            'attachmentable_id' => $failing->id,
            'path' => 'user/'.$owner->id.'/locked.png',
            'thumbnail_path' => null,
        ]);
        $next = $this->createTrashedArticle($owner, 100);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('exists')->andReturnTrue();
        $disk->shouldReceive('delete')->andReturnFalse();
        Storage::set('public', $disk);

        $this->artisan('app:purge-deleted-data')
            ->expectsOutputToContain('article_id='.$failing->id.': RuntimeException')
            ->assertFailed();

        $this->assertDatabaseHas('articles', ['id' => $failing->id]);
        $this->assertDatabaseMissing('articles', ['id' => $next->id]);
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

    public function test_ユーザーの削除が途中で失敗しても、それまでに消した記事を監査ログに残す(): void
    {
        $user = $this->createTrashedUser(91);
        $deleted = Article::factory()->publish()->create(['user_id' => $user->id]);
        $failing = Article::factory()->publish()->create(['user_id' => $user->id]);
        Attachment::factory()->create([
            'user_id' => $user->id,
            'attachmentable_type' => $failing->getMorphClass(),
            'attachmentable_id' => $failing->id,
            'path' => 'user/'.$user->id.'/locked.png',
            'thumbnail_path' => null,
        ]);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('exists')->andReturnTrue();
        $disk->shouldReceive('delete')->andReturnFalse();
        Storage::set('public', $disk);

        Log::shouldReceive('channel')->once()->with('audit')->andReturnSelf();
        Log::shouldReceive('info')->once()->with('論理削除済みユーザーの物理削除', [
            'userId' => $user->id,
            'completed' => false,
            'articleIds' => [$deleted->id],
            'inviteeIds' => [],
            'failure' => 'user_id='.$user->id.': RuntimeException',
        ]);
        Log::shouldReceive('error')->zeroOrMoreTimes();

        $this->artisan('app:purge-deleted-data')->assertFailed();

        $this->assertDatabaseMissing('articles', ['id' => $deleted->id]);
        $this->assertDatabaseHas('articles', ['id' => $failing->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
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
            ->expectsOutputToContain('添付を使っているため消せないユーザー: '.$blocked->id)
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $blocked->id]);
        $this->assertDatabaseMissing('users', ['id' => $purgeable->id]);
    }

    public function test_他のユーザーのプロフィールや本文が添付を使っているユーザーは飛ばす(): void
    {
        $avatarOwner = $this->createTrashedUser(400);
        $avatar = Attachment::factory()->create(['user_id' => $avatarOwner->id]);
        DB::table('profiles')->where('user_id', User::factory()->create()->id)->update(['data' => json_encode(['avatar' => $avatar->id])]);

        $fileOwner = $this->createTrashedUser(400);
        $file = Attachment::factory()->create(['user_id' => $fileOwner->id]);
        $othersArticle = Article::factory()->publish()->create();
        DB::table('articles')->where('id', $othersArticle->id)->update(['contents' => json_encode(['sections' => [['type' => 'image', 'id' => (string) $file->id]]])]);

        $purgeable = $this->createTrashedUser(300);
        config(['purge.max_users_per_run' => 1]);

        $this->artisan('app:purge-deleted-data')
            ->expectsOutputToContain('添付を使っているため消せないユーザー: '.$avatarOwner->id.', '.$fileOwner->id)
            ->assertSuccessful();

        // 消せないユーザーが古い順の枠を占めず、後ろのユーザーが消える
        $this->assertDatabaseMissing('users', ['id' => $purgeable->id]);

        $this->assertDatabaseHas('users', ['id' => $avatarOwner->id]);
        $this->assertDatabaseHas('users', ['id' => $fileOwner->id]);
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
