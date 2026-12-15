<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\DropboxUploadGateway;
use App\Actions\Backup\SyncUploadsToDropbox;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\TestCase;

/**
 * chunk_bytesを本物の下限・上限(4MiB〜32MiB)に収めることを、実際の大きさのファイルで確かめる。
 * 中身は送らず、各リクエストの大きさだけを記録する(メモリを使わないため)。
 */
class SyncUploadsToDropboxChunkRangeTest extends TestCase
{
    private const int MIB = 1024 * 1024;

    private string $source;

    /** @var list<string> */
    private array $requests = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->source = storage_path('framework/testing/uploads-range-'.Str::uuid());
        File::ensureDirectoryExists($this->source.'/1');
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->source));
        config(['upload_backup.source' => $this->source, 'upload_backup.dropbox_path' => 'Backup']);

        $requests = &$this->requests;
        $this->app->instance(DropboxUploadGateway::class, new class($requests) extends DropboxUploadGateway
        {
            /** @param list<string> $requests */
            public function __construct(private array &$requests) {}

            #[\Override]
            public function metadata(string $path): ?array
            {
                return null;
            }

            #[\Override]
            public function upload(string $path, string $contents): void
            {
                $this->requests[] = 'upload:'.strlen($contents);
            }

            #[\Override]
            public function sessionStart(string $chunk): string
            {
                $this->requests[] = 'start:'.strlen($chunk);

                return 'session-1';
            }

            #[\Override]
            public function sessionAppend(string $sessionId, int $offset, string $chunk): void
            {
                $this->requests[] = 'append@'.$offset.':'.strlen($chunk);
            }

            #[\Override]
            public function sessionFinish(string $sessionId, int $offset, string $path): void
            {
                $this->requests[] = 'finish@'.$offset;
            }
        });
    }

    public function test_chunk_size_below_the_lower_bound_is_raised_to_4_mib(): void
    {
        config(['upload_backup.chunk_bytes' => 1]);
        $this->sparseFile('1/a.bin', 4 * self::MIB + 1);

        $this->assertTrue($this->sync());

        $this->assertSame(['start:'.(4 * self::MIB), 'append@'.(4 * self::MIB).':1', 'finish@'.(4 * self::MIB + 1)], $this->requests);
    }

    public function test_file_of_exactly_the_lower_bound_is_sent_in_one_request(): void
    {
        config(['upload_backup.chunk_bytes' => 1]);
        $this->sparseFile('1/a.bin', 4 * self::MIB);

        $this->assertTrue($this->sync());

        $this->assertSame(['upload:'.(4 * self::MIB)], $this->requests);
    }

    public function test_chunk_size_above_the_upper_bound_is_lowered_to_32_mib(): void
    {
        config(['upload_backup.chunk_bytes' => 1024 * self::MIB]);
        $this->sparseFile('1/a.bin', 32 * self::MIB + 1);

        $this->assertTrue($this->sync());

        $this->assertSame(['start:'.(32 * self::MIB), 'append@'.(32 * self::MIB).':1', 'finish@'.(32 * self::MIB + 1)], $this->requests);
    }

    public function test_chunk_size_inside_the_range_is_used_as_is(): void
    {
        config(['upload_backup.chunk_bytes' => 5 * self::MIB]);
        $this->sparseFile('1/a.bin', 11 * self::MIB);

        $this->assertTrue($this->sync());

        $this->assertSame(['start:'.(5 * self::MIB), 'append@'.(5 * self::MIB).':'.(5 * self::MIB), 'append@'.(10 * self::MIB).':'.self::MIB, 'finish@'.(11 * self::MIB)], $this->requests);
    }

    private function sparseFile(string $path, int $size): void
    {
        $absolute = $this->source.'/'.$path;
        $handle = fopen($absolute, 'wb');
        ftruncate($handle, $size);
        fclose($handle);
        touch($absolute, 1_700_000_000);
        clearstatcache();
    }

    private function sync(): bool
    {
        return app(SyncUploadsToDropbox::class)(fn (): bool => false)->complete;
    }
}
