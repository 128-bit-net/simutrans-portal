<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\UploadSourceScanner;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\TestCase;

class UploadSourceScannerTest extends TestCase
{
    public function test_batches_group_files_by_top_level_directory_with_relative_paths(): void
    {
        $source = storage_path('framework/testing/scan-'.Str::uuid());
        File::ensureDirectoryExists($source.'/10/sub');
        File::ensureDirectoryExists($source.'/2');
        File::ensureDirectoryExists($source.'/empty');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($source));
        file_put_contents($source.'/10/a.txt', 'abc');
        file_put_contents($source.'/10/sub/b.txt', 'de');
        file_put_contents($source.'/2/c.txt', 'f');
        file_put_contents($source.'/root.txt', '');
        touch($source.'/2/c.txt', 1_700_000_000);

        $batches = iterator_to_array((new UploadSourceScanner)->batches($source), false);

        $this->assertCount(3, $batches);
        $this->assertSame(['10/a.txt', '10/sub/b.txt'], array_keys($batches[0]));
        $this->assertSame(['size' => 3, 'mtime' => filemtime($source.'/10/a.txt')], $batches[0]['10/a.txt']);
        $this->assertSame(['2/c.txt' => ['size' => 1, 'mtime' => 1_700_000_000]], $batches[1]);
        $this->assertSame(['root.txt'], array_keys($batches[2]));
    }

    public function test_missing_source_is_an_error(): void
    {
        $this->expectException(RuntimeException::class);

        iterator_to_array((new UploadSourceScanner)->batches(storage_path('framework/testing/none-'.Str::uuid())), false);
    }
}
