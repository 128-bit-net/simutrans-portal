<?php

declare(strict_types=1);

namespace Tests\Feature\Seeders;

use App\Actions\DataMask\MaskPersonalData;
use App\Enums\ArticlePostType;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\User;
use Database\Seeders\Verification\AccountSeeder;
use Database\Seeders\VerificationSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\TestCase;

class VerificationSeederTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /**
     * 投入に時間がかかるので、投入後の状態は 1 つのテストでまとめて確かめる
     */
    public function test_seeds_accounts_and_articles_usable_for_verification(): void
    {
        $this->seed(VerificationSeeder::class);

        $this->assertAccountsCanLogin();
        $this->assertCoversAllPostTypesAndStatuses();
        $this->assertCountsAreConsistent();
        $this->assertEdgeCasePagesOpen();
        $this->assertDownloadableFileExists();
        $this->assertRefusesSecondRun();
    }

    public function test_refuses_when_user_exists(): void
    {
        $user = User::factory()->create(['deleted_at' => now()]);

        $this->assertSeederRefuses('ユーザーが登録済みの DB');

        $this->assertSame([$user->id], User::withTrashed()->pluck('id')->all());
    }

    public function test_refuses_outside_local_environment(): void
    {
        config(['app.env' => 'production']);

        $this->assertSeederRefuses('環境でのみ実行できます');

        $this->assertSame(0, User::withTrashed()->count());
    }

    private function assertAccountsCanLogin(): void
    {
        foreach (array_keys(AccountSeeder::ACCOUNTS) as $email) {
            $this->post('/auth/login', ['email' => $email, 'password' => MaskPersonalData::PASSWORD]);

            // 退会済みはログインできず、二段階認証はコードの入力待ちになる
            if (in_array($email, [AccountSeeder::WITHDRAWN, AccountSeeder::TWO_FACTOR], true)) {
                $this->assertGuest();

                continue;
            }
            $this->assertAuthenticatedAs(User::where('email', $email)->firstOrFail());
            auth()->logout();
        }

        // ログインできる共通パスワードのアカウント以外は作らない
        $this->assertSame(21, User::withTrashed()->count());
        $this->assertTrue(User::withTrashed()->get()->every(fn (User $user): bool => Hash::check(MaskPersonalData::PASSWORD, $user->password)));

        $this->assertTrue(User::where('email', AccountSeeder::ADMIN)->firstOrFail()->isAdmin());
        $this->assertNull(User::where('email', AccountSeeder::UNVERIFIED)->firstOrFail()->email_verified_at);
        $this->get('/invite/'.AccountSeeder::INVITATION_CODE)->assertOk();
    }

    private function assertCoversAllPostTypesAndStatuses(): void
    {
        foreach (ArticlePostType::cases() as $postType) {
            $this->assertTrue(Article::where('post_type', $postType)->where('status', ArticleStatus::Publish)->exists(), $postType->value);
        }
        foreach (ArticleStatus::cases() as $status) {
            $this->assertTrue(Article::where('status', $status)->exists(), $status->value);
        }
    }

    private function assertCountsAreConsistent(): void
    {
        foreach (['view_counts', 'conversion_counts'] as $table) {
            $daily = (int) DB::table($table)->where('type', 1)->sum('count');
            $this->assertGreaterThan(0, $daily);
            $this->assertSame($daily, (int) DB::table($table)->where('type', 2)->sum('count'));
            $this->assertSame($daily, (int) DB::table($table)->where('type', 3)->sum('count'));
            $this->assertGreaterThanOrEqual($daily, (int) DB::table($table)->where('type', 4)->sum('count'));
        }
    }

    private function assertEdgeCasePagesOpen(): void
    {
        $articles = Article::withoutGlobalScopes()->with('user')->where('title', 'like', '【検証】%')->get();
        $this->assertGreaterThan(30, $articles->count());

        foreach ($articles as $article) {
            // 退会者は user が null になる
            $isVisible = $article->status === ArticleStatus::Publish && $article->deleted_at === null && $article->user !== null;

            $this->get($article->showUrl())->assertStatus($isVisible ? 200 : 404);
        }
    }

    private function assertDownloadableFileExists(): void
    {
        $author = User::where('email', AccountSeeder::AUTHOR)->firstOrFail();
        $article = $author->articles()->where('post_type', ArticlePostType::AddonPost)->firstOrFail();

        $this->get(route('articles.download', $article))->assertOk()->assertDownload($article->file?->original_name);
    }

    private function assertRefusesSecondRun(): void
    {
        $count = Article::withoutGlobalScopes()->count();

        $this->assertSeederRefuses('ユーザーが登録済みの DB');

        $this->assertSame($count, Article::withoutGlobalScopes()->count());
    }

    private function assertSeederRefuses(string $message): void
    {
        try {
            $this->seed(VerificationSeeder::class);
        } catch (RuntimeException $runtimeException) {
            $this->assertStringContainsString($message, $runtimeException->getMessage());

            return;
        }
        $this->fail('シードが実行されました。');
    }
}
