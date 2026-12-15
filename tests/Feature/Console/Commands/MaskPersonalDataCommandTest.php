<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands;

use App\Actions\DataMask\MaskPersonalData;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\TestCase;

class MaskPersonalDataCommandTest extends TestCase
{
    private const string COMMAND = 'app:mask-personal-data';

    /**
     * マスクせずに残すテーブル
     */
    private const array KEPT_TABLES = [
        'articlables',
        'article_category',
        'article_closure_items',
        'article_closure_runs',
        'article_link_check_histories',
        'article_popularities',
        'article_search_index',
        'article_tag',
        'articles',
        'attachments',
        'categories',
        'controll_options',
        'conversion_counts',
        'file_infos',
        'migrations',
        'mylist_items',
        'mylists',
        'profiles',
        'redirects',
        'tags',
        'upload_backup_files',
        'view_counts',
        'x_digest_logs',
        // testing-schema.sql にだけ残る旧テーブル
        'compressed_images',
        'screenshots',
    ];

    public function test_masks_all_users_including_soft_deleted(): void
    {
        $user = $this->createSensitiveUser();
        $deletedUser = $this->createSensitiveUser(['deleted_at' => now()]);
        $before = (array) DB::table('users')->find($user->id);

        $this->artisan(self::COMMAND, ['--force' => true])->assertSuccessful();

        foreach ([$user, $deletedUser] as $target) {
            $row = DB::table('users')->find($target->id);
            $this->assertSame("dummy.{$target->id}@example.com", $row->email);
            $this->assertTrue(Hash::check('localtest', $row->password));
            $this->assertNull($row->two_factor_secret);
            $this->assertNull($row->two_factor_recovery_codes);
            $this->assertNull($row->two_factor_confirmed_at);
            $this->assertNull($row->remember_token);
            $this->assertNull($row->invitation_code);
        }

        $after = (array) DB::table('users')->find($user->id);
        foreach (['name', 'nickname', 'role', 'email_verified_at', 'updated_at', 'deleted_at'] as $column) {
            $this->assertSame($before[$column], $after[$column], $column);
        }
    }

    public function test_masked_user_with_two_factor_can_login(): void
    {
        $user = $this->createSensitiveUser();

        $this->artisan(self::COMMAND, ['--force' => true])->assertSuccessful();

        $this->post(route('login.store'), [
            'email' => "dummy.{$user->id}@example.com",
            'password' => 'localtest',
        ])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_succeeds_when_another_user_already_has_the_dummy_email(): void
    {
        $first = $this->createSensitiveUser();
        $second = $this->createSensitiveUser();
        DB::table('users')->where('id', $second->id)->update(['email' => "dummy.{$first->id}@example.com"]);

        $this->artisan(self::COMMAND, ['--force' => true])->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $first->id, 'email' => "dummy.{$first->id}@example.com"]);
        $this->assertDatabaseHas('users', ['id' => $second->id, 'email' => "dummy.{$second->id}@example.com"]);
    }

    public function test_deletes_secrets_and_histories(): void
    {
        $user = $this->createSensitiveUser();
        $this->insertSensitiveRows($user);

        $this->artisan(self::COMMAND, ['--force' => true])->assertSuccessful();

        foreach (MaskPersonalData::DELETE_TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        $this->assertDatabaseHas('article_closure_batches', ['user_id' => $user->id, 'last_error' => null]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('profiles', ['user_id' => $user->id]);
    }

    public function test_runs_after_confirmation(): void
    {
        $user = $this->createSensitiveUser();

        $this->artisan(self::COMMAND)
            ->expectsConfirmation('このDBの個人情報・認証情報を書き換え・削除します。続行しますか？', 'yes')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => "dummy.{$user->id}@example.com"]);
    }

    public function test_changes_nothing_when_confirmation_is_declined(): void
    {
        $this->insertSensitiveRows($this->createSensitiveUser());
        $before = $this->snapshot();

        $this->artisan(self::COMMAND)
            ->expectsConfirmation('このDBの個人情報・認証情報を書き換え・削除します。続行しますか？', 'no')
            ->assertFailed();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_changes_nothing_without_interaction_and_force(): void
    {
        $this->insertSensitiveRows($this->createSensitiveUser());
        $before = $this->snapshot();

        $exitCode = Artisan::call(self::COMMAND, ['--no-interaction' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertEquals($before, $this->snapshot());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedEnvironments(): array
    {
        return [
            'production' => ['production', 'production'],
            'staging' => ['staging', 'staging'],
            '起動時の指定だけ local' => ['local', 'production'],
            '設定値だけ local' => ['production', 'local'],
        ];
    }

    #[DataProvider('refusedEnvironments')]
    public function test_refuses_other_environments(string $appEnvironment, string $configEnvironment): void
    {
        $this->insertSensitiveRows($this->createSensitiveUser());
        $before = $this->snapshot();
        $this->app['env'] = $appEnvironment;
        config(['app.env' => $configEnvironment]);

        $this->artisan(self::COMMAND, ['--force' => true])
            ->expectsOutput('local / testing 環境でのみ実行できます。')
            ->assertFailed();

        $this->assertEquals($before, $this->snapshot());
    }

    public function test_runs_in_local_environment(): void
    {
        $this->app['env'] = 'local';
        config(['app.env' => 'local']);

        $this->assertNull(app(MaskPersonalData::class)->refusalReason());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function refusedConnections(): array
    {
        return [
            'リモートのホスト' => [['host' => 'db.example.com'], '接続先ホストが 127.0.0.1 / localhost / ::1 の DB でのみ実行できます。'],
            'ソケット指定' => [['unix_socket' => '/tmp/mysql.sock'], 'ソケット接続（DB_SOCKET）の DB では実行できません。'],
        ];
    }

    /**
     * @param  array<string, string>  $overrides
     */
    #[DataProvider('refusedConnections')]
    public function test_refuses_other_database_connections(array $overrides, string $message): void
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.refused' => [...config("database.connections.{$default}"), ...$overrides]]);
        DB::setDefaultConnection('refused');

        try {
            // 接続する前に拒否するので、存在しない接続先でもエラーにならない
            $this->assertSame($message, app(MaskPersonalData::class)->refusalReason());
            $this->artisan(self::COMMAND, ['--force' => true])
                ->expectsOutput($message)
                ->assertFailed();
        } finally {
            DB::setDefaultConnection($default);
        }
    }

    public function test_action_refuses_when_called_directly(): void
    {
        $user = $this->createSensitiveUser();
        $this->app['env'] = 'production';
        $message = null;

        try {
            app(MaskPersonalData::class)();
        } catch (RuntimeException $runtimeException) {
            $message = $runtimeException->getMessage();
        }

        $this->assertSame('local / testing 環境でのみ実行できます。', $message);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => $user->email]);
    }

    /**
     * テーブルが増えたら、マスクが必要かを判断してから一覧に加える
     */
    public function test_every_table_is_classified(): void
    {
        $expected = [...self::KEPT_TABLES, ...MaskPersonalData::DELETE_TABLES, 'users', 'article_closure_batches'];
        $actual = Schema::getTableListing(Schema::getCurrentSchemaName(), false);
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function createSensitiveUser(array $attributes = []): User
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update([
            'two_factor_secret' => 'secret-from-production',
            'two_factor_recovery_codes' => 'codes-from-production',
            'two_factor_confirmed_at' => now(),
            ...$attributes,
        ]);

        return $user;
    }

    private function insertSensitiveRows(User $user): void
    {
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class,
            'tokenable_id' => $user->id,
            'name' => 'token',
            'token' => str_repeat('a', 64),
        ]);
        DB::table('password_resets')->insert(['email' => $user->email, 'token' => 'token']);
        DB::table('sessions')->insert(['id' => 'session', 'payload' => 'payload', 'last_activity' => 1]);
        DB::table('oauth_tokens')->insert([
            'application' => 'twitter',
            'token_type' => 'bearer',
            'scope' => 'tweet.write',
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'expired_at' => now(),
        ]);
        DB::table('login_histories')->insert(['user_id' => $user->id, 'ip' => '192.0.2.1', 'ua' => 'ua', 'referer' => '']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]);
        DB::table('failed_jobs')->insert(['uuid' => 'uuid', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => $user->email]);
        DB::table('cache')->insert(['key' => $user->email.'|192.0.2.1', 'value' => 'i:1;', 'expiration' => 1]);
        DB::table('cache_locks')->insert(['key' => 'lock', 'owner' => 'owner', 'expiration' => 1]);

        $runId = DB::table('article_closure_runs')->insertGetId([
            'kind' => 'publish',
            'status' => 'finalized',
            'started_at' => now(),
            'heartbeat_at' => now(),
        ]);
        DB::table('article_closure_batches')->insert([
            'run_id' => $runId,
            'user_id' => $user->id,
            'status' => 'failed',
            'last_error' => "rejected: {$user->email}",
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['users', 'article_closure_batches', ...MaskPersonalData::DELETE_TABLES] as $table) {
            $snapshot[$table] = DB::table($table)->get()->all();
        }

        return $snapshot;
    }
}
