<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\SyncUploadsToLocal;
use App\Actions\Backup\UploadSyncResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\TestCase;

class SyncUploadsToLocalTest extends TestCase
{
    private string $source;

    private string $destination;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $base = storage_path('framework/testing/local-'.Str::uuid());
        $this->source = $base.'/source';
        $this->destination = $base.'/destination';
        File::ensureDirectoryExists($this->source.'/1');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($base));
        config(['upload_backup.source' => $this->source, 'upload_backup.local_backup' => $this->destination]);
    }

    public function test_copies_new_files_with_their_modification_time(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->writeSource('top.txt', 'top', 1_700_000_100);

        $result = $this->sync();

        $this->assertSame(2, $result->transferred);
        $this->assertTrue($result->complete);
        $this->assertSame('hello', file_get_contents($this->destination.'/1/a.txt'));
        $this->assertSame(1_700_000_000, filemtime($this->destination.'/1/a.txt'));
        $this->assertSame('top', file_get_contents($this->destination.'/top.txt'));
        $this->assertFileDoesNotExist($this->destination.'/1/a.txt.part');
    }

    public function test_unchanged_files_are_skipped_and_changed_files_are_replaced(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->sync();

        $this->assertSame(0, $this->sync()->transferred);

        $this->writeSource('1/a.txt', 'hello world', 1_700_000_500);
        $this->assertSame(1, $this->sync()->transferred);
        $this->assertSame('hello world', file_get_contents($this->destination.'/1/a.txt'));
    }

    public function test_files_deleted_from_the_source_stay_in_the_destination(): void
    {
        $this->writeSource('1/a.txt', 'hello', 1_700_000_000);
        $this->sync();

        unlink($this->source.'/1/a.txt');
        $result = $this->sync();

        $this->assertTrue($result->complete);
        $this->assertFileExists($this->destination.'/1/a.txt');
    }

    public function test_time_limit_stops_the_run_and_the_next_run_continues(): void
    {
        $this->writeSource('1/a.txt', 'aaa', 1_700_000_000);
        $this->writeSource('1/b.txt', 'bbb', 1_700_000_000);

        $checks = 0;
        $first = app(SyncUploadsToLocal::class)(function () use (&$checks): bool {
            return ++$checks > 1;
        });

        $this->assertSame(1, $first->transferred);
        $this->assertFalse($first->complete);

        $second = $this->sync();
        $this->assertSame(1, $second->transferred);
        $this->assertTrue($second->complete);
    }

    public function test_failed_files_are_reported_by_path_and_do_not_stop_the_others(): void
    {
        $this->writeSource('1/a.txt', 'aaa', 1_700_000_000);
        $this->writeSource('1/b.txt', 'bbb', 1_700_000_000);
        // 複製先に同じ名前のディレクトリがあり、置き換えられない
        File::ensureDirectoryExists($this->destination.'/1/a.txt');

        $result = $this->sync();

        $this->assertSame(1, $result->failed);
        $this->assertSame(1, $result->transferred);
        $this->assertFalse($result->complete);
        $this->assertSame(['1/a.txt'], $result->failedPaths);
        $this->assertSame(['RuntimeException'], $result->failureCodes);
    }

    public function test_missing_source_is_complete_with_nothing_to_do(): void
    {
        File::deleteDirectory($this->source);

        $result = $this->sync();

        $this->assertSame(0, $result->transferred);
        $this->assertTrue($result->complete);
    }

    private function writeSource(string $path, string $contents, int $mtime): void
    {
        $absolute = $this->source.'/'.$path;
        File::ensureDirectoryExists(dirname($absolute));
        file_put_contents($absolute, $contents);
        touch($absolute, $mtime);
        clearstatcache();
    }

    private function sync(): UploadSyncResult
    {
        return app(SyncUploadsToLocal::class)(fn (): bool => false);
    }
}
