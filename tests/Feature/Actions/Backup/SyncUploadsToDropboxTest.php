<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\DropboxUploadGateway;
use App\Actions\Backup\SyncUploadsToDropbox;
use App\Actions\Backup\UploadSyncResult;
use App\Models\UploadBackupFile;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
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
    }

    public function test_new_files_are_uploaded_and_recorded_in_the_ledger(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->writeSource('2/b.txt', '', 1_700_000_001);

        $result = $this->sync();

        $this->assertSame(2, $result->transferred);
        $this->assertTrue($result->complete);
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
        $this->assertTrue($result->complete);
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

        $this->assertTrue($result->complete);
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

        $this->assertTrue($result->complete);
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

        $this->assertTrue($result->complete);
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
        $this->assertTrue($result->complete);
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

    public function test_unrecoverable_dropbox_error_on_a_session_clears_it_so_the_next_run_starts_over(): void
    {
        $contents = str_repeat('0123456789', 5);
        $this->writeSource('1/big.bin', $contents, 1_700_000_000);
        $this->sync(expireAfterChecks: 2);
        $this->gateway->finishFailure = new BadRequest(new Response(409, [], '{"error_summary":"path/conflict/folder/..","error":{".tag":"path"}}'));

        $failed = $this->sync();

        $this->assertSame(1, $failed->failed);
        $this->assertNull(UploadBackupFile::query()->where('path', '1/big.bin')->sole()->session_id);

        $retry = $this->sync();
        $this->assertTrue($retry->complete);
        $this->assertSame($contents, $this->gateway->files['/Backup/user-uploads/1/big.bin']);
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

        $this->assertTrue($result->complete);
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
