<?php

declare(strict_types=1);

namespace App\Actions\Backup;

use Closure;
use RuntimeException;
use Throwable;

/**
 * ユーザーアップロードファイルをローカルの複製先へ差分だけコピーする。
 * サイズと更新時刻が同じファイルは何もしない。同期元で消えたファイルは複製先に残す(ADR-0007)。
 */
class SyncUploadsToLocal
{
    private const int MAX_CONSECUTIVE_FAILURES = 3;

    public function __construct(private readonly UploadSourceScanner $scanner) {}

    /**
     * @param  Closure(): bool  $expired  この実行の持ち時間を使い切ったか
     */
    public function __invoke(Closure $expired): UploadSyncResult
    {
        $source = (string) config('upload_backup.source');
        $destination = rtrim((string) config('upload_backup.local_backup'), '/\\');
        $transferred = 0;
        $failed = 0;
        $consecutiveFailures = 0;
        $failureCodes = [];

        foreach ($this->scanner->batches($source) as $batch) {
            foreach ($batch as $path => $file) {
                $path = (string) $path;
                $target = $destination.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
                if ($this->isUpToDate($target, $file['size'], $file['mtime'])) {
                    continue;
                }

                if ($expired()) {
                    return new UploadSyncResult($transferred, $failed, false, $failureCodes);
                }

                try {
                    $this->copy($source.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path), $target, $file['mtime']);
                    $transferred++;
                    $consecutiveFailures = 0;
                } catch (Throwable $throwable) {
                    $failed++;
                    $consecutiveFailures++;
                    $failureCodes[] = class_basename($throwable);
                    if ($consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                        return new UploadSyncResult($transferred, $failed, false, array_values(array_unique($failureCodes)));
                    }
                }
            }
        }

        return new UploadSyncResult($transferred, $failed, $failed === 0, array_values(array_unique($failureCodes)));
    }

    private function isUpToDate(string $target, int $size, int $mtime): bool
    {
        clearstatcache(true, $target);

        return is_file($target) && filesize($target) === $size && filemtime($target) === $mtime;
    }

    /**
     * 途中で強制終了されても中途半端なファイルが複製先に残らないよう、一時ファイルへ書いてから置き換える。
     */
    private function copy(string $from, string $to, int $mtime): void
    {
        $directory = dirname($to);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Failed to create the destination directory.');
        }

        $temporary = $to.'.part';
        if (! @copy($from, $temporary)) {
            @unlink($temporary);
            throw new RuntimeException('Failed to copy the file.');
        }

        @touch($temporary, $mtime);
        if (! @rename($temporary, $to)) {
            @unlink($temporary);
            throw new RuntimeException('Failed to replace the destination file.');
        }
    }
}
