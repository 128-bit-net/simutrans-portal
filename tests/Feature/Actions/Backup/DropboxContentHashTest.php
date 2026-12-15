<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\SyncUploadsToDropbox;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Feature\TestCase;

/**
 * Dropboxのcontent_hashの計算を、Dropbox公式のドキュメントの例で確かめる。
 * 出典: https://www.dropbox.com/developers/reference/content-hash
 * 例の画像(9,711,423バイト)は3ブロックに分かれ、ブロックごとのSHA-256と全体のcontent_hashが載っている。
 * 画像そのものは取得していないため、(1)ブロックのSHA-256から全体を求める部分は載っている値で、
 * (2)ファイルを4MiBごとに区切る部分は同じサイズ(4194304, 4194304, 1322815)のファイルで確かめる。
 */
class DropboxContentHashTest extends TestCase
{
    private const array DOCUMENTED_BLOCK_SHA256 = [
        '2a846fa617c3361fc117e1c5c1e1838c336b6a5cef982c1a2d9bdf68f2f1992a',
        'c68469027410ea393eba6551b9fa1e26db775f00eae70a0c3c129a0011a39cf9',
        '7376192de020925ce6c5ef5a8a0405e931b0a9a8c75517aacd9ca24a8a56818b',
    ];

    private const string DOCUMENTED_CONTENT_HASH = '485291fa0ee50c016982abbfa943957bcd231aae0492ccbaa22c58e3997b35e0';

    public function test_block_hashes_are_combined_as_documented(): void
    {
        $digests = array_map(hex2bin(...), self::DOCUMENTED_BLOCK_SHA256);

        $this->assertSame(self::DOCUMENTED_CONTENT_HASH, SyncUploadsToDropbox::combineBlockDigests($digests));
    }

    public function test_file_is_split_into_4_mib_blocks(): void
    {
        // ドキュメントの例と同じ大きさ(9,711,423バイト = 4194304 + 4194304 + 1322815)
        $path = storage_path('framework/testing/hash-'.Str::uuid().'.bin');
        File::ensureDirectoryExists(dirname($path));
        $this->beforeApplicationDestroyed(fn () => File::delete($path));
        $handle = fopen($path, 'wb');
        foreach ([['a', 4194304], ['b', 4194304], ['c', 1322815]] as [$byte, $length]) {
            fwrite($handle, str_repeat($byte, $length));
        }

        fclose($handle);
        $this->assertSame(9_711_423, filesize($path));

        $expected = SyncUploadsToDropbox::combineBlockDigests([
            hash('sha256', str_repeat('a', 4194304), true),
            hash('sha256', str_repeat('b', 4194304), true),
            hash('sha256', str_repeat('c', 1322815), true),
        ]);
        $this->assertSame($expected, app(SyncUploadsToDropbox::class)->contentHash($path));
    }

    public function test_empty_file_hashes_the_empty_string(): void
    {
        // ドキュメント: 長さ0のファイルにブロックは無く、連結した文字列は空になる
        $path = storage_path('framework/testing/hash-'.Str::uuid().'.bin');
        File::ensureDirectoryExists(dirname($path));
        $this->beforeApplicationDestroyed(fn () => File::delete($path));
        file_put_contents($path, '');

        $this->assertSame(hash('sha256', ''), app(SyncUploadsToDropbox::class)->contentHash($path));
    }
}
