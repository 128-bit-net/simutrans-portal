<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\DropboxUploadGateway;
use App\Actions\Backup\SyncUploadsToDropbox;
use App\Actions\Backup\UploadSourceScanner;
use App\Actions\Backup\UploadSyncResult;
use App\Exceptions\UploadBackupDestinationUnsafeException;
use App\Models\UploadBackupFile;
use App\Repositories\UploadBackupFileRepository;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Spatie\Dropbox\Client;
use Spatie\Dropbox\Exceptions\BadRequest;
use Tests\Feature\TestCase;

class SyncUploadsToDropboxTest extends TestCase
{
    private string $source;

    private FakeDropboxUploadGateway $gateway;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->source = storage_path('framework/testing/uploads-'.Str::uuid());
        File::ensureDirectoryExists($this->source.'/1');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->source));
        config([
            'upload_backup.source' => $this->source,
            'upload_backup.dropbox_path' => 'Backup/user-uploads',
            'upload_backup.chunk_bytes' => 10,
        ]);
        $this->gateway = new FakeDropboxUploadGateway;
        $this->app->instance(DropboxUploadGateway::class, $this->gateway);
        // 実際の分割サイズは4MiB以上に収められる。分割の動きを小さいファイルで確かめるため、下限だけ外す
        // (範囲そのものはSyncUploadsToDropboxChunkRangeTestで本物の下限・上限で確かめる)
        $this->app->bind(SyncUploadsToDropbox::class, fn ($app): SyncUploadsToDropbox => new class($app->make(UploadSourceScanner::class), $app->make(DropboxUploadGateway::class), $app->make(UploadBackupFileRepository::class)) extends SyncUploadsToDropbox
        {
            #[\Override]
            protected function minChunkBytes(): int
            {
                return 1;
            }
        });
    }

    public function test_new_files_are_uploaded_and_recorded_in_the_ledger(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->writeSource('2/b.txt', '', 1_700_000_001);

        $result = $this->sync();

        $this->assertSame(2, $result->transferred);
        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame('hello', $this->gateway->files['/Backup/user-uploads/1/a.txt']);
        $this->assertSame('', $this->gateway->files['/Backup/user-uploads/2/b.txt']);
        $row = UploadBackupFile::query()->where('path', '1/a.txt')->firstOrFail();
        $this->assertSame(5, $row->synced_size);
        $this->assertSame(1_700_000_000, $row->synced_mtime);
    }

    public function test_unchanged_files_are_not_sent_again_and_dropbox_is_not_listed_or_even_called(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->sync();
        $this->gateway->calls = [];

        $result = $this->sync();

        $this->assertSame(0, $result->transferred);
        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame([], $this->gateway->calls);
    }

    public function test_modified_files_are_overwritten(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->sync();

        $this->writeSource('1/a.txt', 'hello world!', 1_700_000_500);
        $result = $this->sync();

        $this->assertSame(1, $result->transferred);
        $this->assertSame('hello world!', $this->gateway->files['/Backup/user-uploads/1/a.txt']);
        $this->assertSame(12, UploadBackupFile::query()->where('path', '1/a.txt')->firstOrFail()->synced_size);
    }

    public function test_deleted_source_files_are_not_deleted_from_dropbox_nor_from_the_ledger(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->sync();

        unlink($this->source.'/1/a.txt');
        $result = $this->sync();

        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame('hello', $this->gateway->files['/Backup/user-uploads/1/a.txt']);
        $this->assertSame([], $this->gateway->callsOf('delete'));
        $this->assertDatabaseHas('upload_backup_files', ['path' => '1/a.txt']);
    }

    public function test_large_files_are_sent_in_chunks_with_an_upload_session(): void
    {
        $contents = str_repeat('0123456789', 3).'abc';
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);

        $result = $this->sync();

        $this->assertSame(1, $result->transferred);
        $this->assertSame($contents, $this->gateway->files['/Backup/user-uploads/1/big.bin']);
        $this->assertSame(['start', 'append:10', 'append:20', 'append:30', 'finish:/Backup/user-uploads/1/big.bin'], array_values(array_filter($this->gateway->calls, fn (string $call): bool => ! str_starts_with($call, 'metadata'))));
        $this->assertSame([], $this->gateway->sessions);
    }

    public function test_interrupted_large_file_resumes_from_the_recorded_position_without_resending(): void
    {
        $contents = str_repeat('0123456789', 5);
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);

        $first = $this->sync(expireAfterChecks: 2);

        $this->assertFalse($first->complete);
        $this->assertSame(0, $first->transferred);
        $row = UploadBackupFile::query()->where('path', '1/big.bin')->firstOrFail();
        $this->assertSame(20, $row->session_offset);
        $this->assertArrayNotHasKey('/Backup/user-uploads/1/big.bin', $this->gateway->files);

        $this->gateway->calls = [];
        $second = $this->sync();

        $this->assertTrue($second->complete);
        $this->assertSame(1, $second->transferred);
        $this->assertSame(['append:20', 'append:30', 'append:40', 'finish:/Backup/user-uploads/1/big.bin'], $this->gateway->calls);
        $this->assertSame($contents, $this->gateway->files['/Backup/user-uploads/1/big.bin']);
        $this->assertNull(UploadBackupFile::query()->where('path', '1/big.bin')->firstOrFail()->session_id);
    }

    public function test_session_is_discarded_when_the_file_changed_after_it_started(): void
    {
        $this->writeSource('1/big.bin', str_repeat('a', 50), 1_700_000_000);
        $this->sync(expireAfterChecks: 2);

        $this->writeSource('1/big.bin', str_repeat('b', 40), 1_700_000_900);
        $this->gateway->calls = [];
        $this->sync();

        $this->assertSame('start', $this->gateway->calls[0]);
        $this->assertSame(str_repeat('b', 40), $this->gateway->files['/Backup/user-uploads/1/big.bin']);
    }

    public function test_position_mismatch_after_a_kill_before_the_ledger_was_saved_resumes_from_dropbox_position(): void
    {
        $contents = str_repeat('0123456789', 5);
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        $this->sync(expireAfterChecks: 2);
        // 送信は届いたが、台帳へ書く前に強制終了された状態
        $this->gateway->sessions['session-1'] .= substr($contents, 20, 10);

        $this->gateway->calls = [];
        $result = $this->sync();

        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame(['append:20', 'append:30', 'append:40', 'finish:/Backup/user-uploads/1/big.bin'], $this->gateway->calls);
        $this->assertSame($contents, $this->gateway->files['/Backup/user-uploads/1/big.bin']);
    }

    public function test_expired_session_is_restarted_from_the_beginning(): void
    {
        $contents = str_repeat('0123456789', 5);
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        $this->sync(expireAfterChecks: 2);
        $this->gateway->sessions = [];

        $this->gateway->calls = [];
        $result = $this->sync();

        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame(['append:20', 'start', 'append:10', 'append:20', 'append:30', 'append:40', 'finish:/Backup/user-uploads/1/big.bin'], $this->gateway->calls);
        $this->assertSame($contents, $this->gateway->files['/Backup/user-uploads/1/big.bin']);
    }

    public function test_file_already_on_dropbox_with_the_same_content_is_adopted_without_uploading(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->gateway->files['/Backup/user-uploads/1/a.txt'] = 'hello';

        $result = $this->sync();

        $this->assertSame(0, $result->transferred);
        $this->assertSame(1, $result->adopted);
        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame([], $this->gateway->callsOf('upload'));
        $this->assertDatabaseHas('upload_backup_files', ['path' => '1/a.txt', 'synced_size' => 5, 'synced_mtime' => 1_700_000_000]);
    }

    public function test_file_on_dropbox_with_different_content_is_overwritten(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->gateway->files['/Backup/user-uploads/1/a.txt'] = 'HELLO';

        $result = $this->sync();

        $this->assertSame(1, $result->transferred);
        $this->assertSame('hello', $this->gateway->files['/Backup/user-uploads/1/a.txt']);
    }

    public function test_one_failing_file_does_not_block_the_others_and_result_is_not_complete(): void
    {
        $this->writeSource('1/a.txt', 'aaa', 1_700_000_000);
        $this->writeSource('1/b.txt', 'bbb', 1_700_000_000);
        $this->gateway->failUploads = 1;

        $result = $this->sync();

        $this->assertSame(1, $result->transferred);
        $this->assertSame(1, $result->failed);
        $this->assertFalse($result->complete);
        $this->assertSame(['RuntimeException'], $result->failureCodes);
        $this->assertDatabaseMissing('upload_backup_files', ['path' => '1/a.txt']);

        $retry = $this->sync();
        $this->assertTrue($retry->complete);
        $this->assertSame('aaa', $this->gateway->files['/Backup/user-uploads/1/a.txt']);
    }

    public function test_failing_files_never_starve_the_files_after_them(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->writeSource('1/'.$name.'.txt', $name, 1_700_000_000);
        }
        $this->writeSource('1/z.txt', 'good', 1_700_000_000);
        $this->gateway->failUploads = 3;

        $result = $this->sync();

        $this->assertSame(3, $result->failed);
        $this->assertSame(1, $result->transferred);
        $this->assertSame('good', $this->gateway->files['/Backup/user-uploads/1/z.txt']);
        $this->assertFalse($result->complete);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unusableSessionProvider(): array
    {
        return [
            'finish: lookup_failed' => ['{"error_summary":"lookup_failed/too_large/..","error":{".tag":"lookup_failed"}}'],
            'append: not_closed' => ['{"error_summary":"not_closed/..","error":{".tag":"not_closed"}}'],
            'append: too_large' => ['{"error_summary":"too_large/..","error":{".tag":"too_large"}}'],
            'append: concurrent session' => ['{"error_summary":"concurrent_session_invalid_offset/..","error":{".tag":"concurrent_session_invalid_offset"}}'],
        ];
    }

    #[DataProvider('unusableSessionProvider')]
    public function test_session_that_dropbox_can_no_longer_use_is_discarded_so_the_next_run_starts_over(string $body): void
    {
        $contents = str_repeat('0123456789', 5);
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        $this->gateway->finishFailure = new BadRequest(new Response(409, [], $body));

        $failed = $this->sync();

        $this->assertSame(1, $failed->failed);
        $this->assertNull(UploadBackupFile::query()->where('path', '1/big.bin')->sole()->session_id);

        $retry = $this->sync();
        $this->assertTrue($retry->complete);
        $this->assertSame($contents, $this->gateway->files['/Backup/user-uploads/1/big.bin']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function writeErrorProvider(): array
    {
        return [
            'out of space' => ['{"error_summary":"path/insufficient_space/..","error":{".tag":"path","path":{".tag":"insufficient_space"}}}'],
            'conflict' => ['{"error_summary":"path/conflict/folder/..","error":{".tag":"path","path":{".tag":"conflict"}}}'],
            'no write permission' => ['{"error_summary":"path/no_write_permission/..","error":{".tag":"path","path":{".tag":"no_write_permission"}}}'],
        ];
    }

    #[DataProvider('writeErrorProvider')]
    public function test_write_error_on_finish_keeps_the_session_and_the_next_run_only_finishes_it(string $body): void
    {
        $contents = str_repeat('0123456789', 5);
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        $this->gateway->finishFailure = new BadRequest(new Response(409, [], $body));

        $failed = $this->sync();

        $this->assertSame(1, $failed->failed);
        $row = UploadBackupFile::query()->where('path', '1/big.bin')->sole();
        $this->assertSame('session-1', $row->session_id);
        $this->assertSame(50, $row->session_offset);
        $this->gateway->calls = [];

        $retry = $this->sync();

        $this->assertTrue($retry->complete);
        $this->assertSame(1, $retry->transferred);
        // 先頭から送り直さず、確定だけをやり直す
        $this->assertSame([], $this->gateway->callsOf('start'));
        $this->assertSame([], $this->gateway->callsOf('append'));
        $this->assertCount(1, $this->gateway->callsOf('finish'));
        $this->assertSame($contents, $this->gateway->files['/Backup/user-uploads/1/big.bin']);
        $this->assertNull(UploadBackupFile::query()->where('path', '1/big.bin')->sole()->session_id);
    }

    public function test_closed_session_on_finish_is_adopted_when_the_content_on_dropbox_matches(): void
    {
        // 本物のゲートウェイ+偽の応答: 確定済みのセッションへ再度finishすると、Dropboxはlookup_failed/closedを返す
        $contents = str_repeat('0123456789', 2).'abcde';
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        $requests = [];
        $this->app->instance(DropboxUploadGateway::class, $this->realGateway([
            // 台帳に行が無い最初の1回は、Dropboxに同じファイルが既にあるかを確かめる(無い)
            new Response(409, [], '{"error_summary":"path/not_found/..","error":{".tag":"path","path":{".tag":"not_found"}}}'),
            new Response(200, [], '{"session_id":"sid-1"}'),
            new Response(200, [], 'null'),
            new Response(200, [], 'null'),
            new Response(409, [], '{"error_summary":"lookup_failed/closed/..","error":{".tag":"lookup_failed","lookup_failed":{".tag":"closed"}}}'),
            new Response(200, [], json_encode(['.tag' => 'file', 'size' => strlen($contents), 'content_hash' => FakeDropboxUploadGateway::contentHash($contents)], JSON_THROW_ON_ERROR)),
        ], $requests));

        $result = $this->sync();

        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame(0, $result->failed);
        $this->assertSame(0, $result->transferred);
        $this->assertSame(1, $result->adopted);
        $this->assertCount(6, $requests);
        $row = UploadBackupFile::query()->where('path', '1/big.bin')->sole();
        $this->assertTrue($row->isSyncedWith(strlen($contents), 1_700_000_000));
        $this->assertNull($row->session_id);
    }

    public function test_closed_session_on_finish_restarts_when_the_content_on_dropbox_differs(): void
    {
        $contents = str_repeat('0123456789', 2).'abcde';
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        $requests = [];
        $closed = '{"error_summary":"lookup_failed/closed/..","error":{".tag":"lookup_failed","lookup_failed":{".tag":"closed"}}}';
        $this->app->instance(DropboxUploadGateway::class, $this->realGateway([
            // 台帳に行が無い最初の1回は、Dropboxに同じファイルが既にあるかを確かめる(無い)
            new Response(409, [], '{"error_summary":"path/not_found/..","error":{".tag":"path","path":{".tag":"not_found"}}}'),
            new Response(200, [], '{"session_id":"sid-1"}'),
            new Response(200, [], 'null'),
            new Response(200, [], 'null'),
            new Response(409, [], $closed),
            // 別の内容(サイズが違う)が置かれている → 送信済みとは扱わず、先頭から送り直す
            new Response(200, [], '{".tag":"file","size":3,"content_hash":"x"}'),
            new Response(200, [], '{"session_id":"sid-2"}'),
            new Response(200, [], 'null'),
            new Response(200, [], 'null'),
            new Response(200, [], '{"name":"big.bin"}'),
        ], $requests));

        $result = $this->sync();

        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame(1, $result->transferred);
        $this->assertSame(0, $result->adopted);
        $this->assertCount(10, $requests);
    }

    public function test_chunks_never_read_beyond_the_size_recorded_for_the_file(): void
    {
        $contents = str_repeat('0123456789', 4).'abcde';
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        // 最初の分を送った直後に、送信中のファイルが伸びる
        $this->gateway->afterAppend = function (): void {
            $this->gateway->afterAppend = null;
            file_put_contents($this->source.'/1/big.bin', str_repeat('Z', 20), FILE_APPEND);
        };

        $this->sync();

        $this->assertSame(['append:10', 'append:20', 'append:30', 'append:40'], $this->gateway->callsOf('append'));
        // 台帳に記録した時点のサイズ(45)を超えて送らない
        $this->assertSame($contents, $this->gateway->files['/Backup/user-uploads/1/big.bin']);
        $this->assertSame(['finish:/Backup/user-uploads/1/big.bin'], $this->gateway->callsOf('finish'));
    }

    public function test_failed_paths_are_reported_up_to_five_without_duplicating_failure_codes(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $name) {
            $this->writeSource('1/'.$name.'.txt', $name, 1_700_000_000);
        }

        $this->gateway->failUploads = 7;

        $result = $this->sync();

        $this->assertSame(7, $result->failed);
        $this->assertSame(['1/a.txt', '1/b.txt', '1/c.txt', '1/d.txt', '1/e.txt'], $result->failedPaths);
        $this->assertSame(['RuntimeException'], $result->failureCodes);
    }

    public function test_failure_codes_are_unique_also_when_the_run_stops_in_the_middle_of_a_large_file(): void
    {
        $this->writeSource('1/a.txt', 'aaa', 1_700_000_000);
        $this->writeSource('1/b.txt', 'bbb', 1_700_000_000);
        $this->writeSource('1/c.bin', str_repeat('0123456789', 5), 1_700_000_000);
        $this->gateway->failUploads = 2;

        // a, b, cの3回の確認の後、c の最初の分割を送ったところで時間切れになる
        $result = $this->sync(expireAfterChecks: 4);

        $this->assertFalse($result->complete);
        $this->assertSame(2, $result->failed);
        $this->assertSame(['RuntimeException'], $result->failureCodes);
        $this->assertSame(['1/a.txt', '1/b.txt'], $result->failedPaths);
    }

    public function test_rate_limit_error_keeps_the_session(): void
    {
        $this->writeSource('1/big.bin', str_repeat('0123456789', 5), 1_700_000_000);
        $this->sync(expireAfterChecks: 2);
        $this->gateway->finishFailure = new BadRequest(new Response(409, [], '{"error_summary":"too_many_write_operations/..","error":{".tag":"too_many_write_operations"}}'));
        $this->gateway->sessions['session-1'] .= str_repeat('x', 30);

        $this->sync();

        $this->assertNotNull(UploadBackupFile::query()->where('path', '1/big.bin')->sole()->session_id);
    }

    public function test_kill_between_finish_and_ledger_write_adopts_the_finished_file_without_resending(): void
    {
        $contents = str_repeat('0123456789', 5);
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        // 確定は届いて(セッションは消えた)、台帳へ書く前に強制終了された状態
        $this->gateway->files['/Backup/user-uploads/1/big.bin'] = $contents;
        UploadBackupFile::factory()->inSession('session-1', 50, 50, 1_700_000_000)->create(['path' => '1/big.bin']);

        $result = $this->sync();

        $this->assertTrue($result->complete, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame(0, $result->transferred);
        $this->assertSame(1, $result->adopted);
        $this->assertSame([], $this->gateway->callsOf('start'));
        $row = UploadBackupFile::query()->where('path', '1/big.bin')->sole();
        $this->assertTrue($row->isSyncedWith(50, 1_700_000_000));
        $this->assertNull($row->session_id);
    }

    public function test_time_limit_stops_before_the_next_file_and_reports_incomplete(): void
    {
        $this->writeSource('1/a.txt', 'aaa', 1_700_000_000);
        $this->writeSource('1/b.txt', 'bbb', 1_700_000_000);

        $result = $this->sync(expireAfterChecks: 1);

        $this->assertSame(1, $result->transferred);
        $this->assertFalse($result->complete);
        $this->assertSame(0, $result->failed);
    }

    #[DataProvider('destinationsInsideBackupFolder')]
    public function test_nothing_is_sent_when_the_destination_is_inside_the_backup_folder(string $backupName, string $destination): void
    {
        config(['backup.backup.name' => $backupName, 'upload_backup.dropbox_path' => $destination]);
        $this->writeSource('1/a.zip', 'hello', 1_700_000_000);

        try {
            $this->sync();
            $this->fail('バックアップのフォルダの中には送らない');
        } catch (UploadBackupDestinationUnsafeException) {
        }

        $this->assertSame([], $this->gateway->calls);
        $this->assertSame(0, UploadBackupFile::query()->count());
    }

    /** @return array<string, array{string, string}> */
    public static function destinationsInsideBackupFolder(): array
    {
        return [
            '中のフォルダ' => ['Portal', 'Portal/user-uploads'],
            '大文字小文字違い' => ['Portal', 'portal/User-Uploads'],
            '余分なスラッシュ' => ['Portal/', '//Portal//user-uploads'],
            'フォルダそのもの' => ['Portal', 'Portal'],
            'バックアップ名が空' => ['', 'uploads'],
        ];
    }

    public function test_a_sibling_folder_that_starts_with_the_backup_name_is_allowed(): void
    {
        config(['backup.backup.name' => 'Portal', 'upload_backup.dropbox_path' => 'Portal uploads']);
        $this->writeSource('1/a.zip', 'hello', 1_700_000_000);

        $this->assertSame(1, $this->sync()->transferred);
        $this->assertSame('hello', $this->gateway->files['/Portal uploads/1/a.zip']);
    }

    /**
     * @param  list<Response>  $responses
     * @param  list<array{request: RequestInterface}>  $history
     */
    private function realGateway(array $responses, array &$history): DropboxUploadGateway
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));

        return new DropboxUploadGateway(new Client('token', new GuzzleClient(['handler' => $stack])));
    }

    private function writeSource(string $path, string $contents, int $mtime): void
    {
        $absolute = $this->source.'/'.$path;
        File::ensureDirectoryExists(dirname($absolute));
        file_put_contents($absolute, $contents);
        touch($absolute, $mtime);
        clearstatcache();
    }

    private function sync(?int $expireAfterChecks = null): UploadSyncResult
    {
        $checks = 0;

        return app(SyncUploadsToDropbox::class)(function () use (&$checks, $expireAfterChecks): bool {
            return $expireAfterChecks !== null && ++$checks > $expireAfterChecks;
        });
    }
}
