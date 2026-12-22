<?php

declare(strict_types=1);

namespace App\Actions\Backup;

use FilesystemIterator;
use Generator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * 同期元のファイルを一覧にする。数が増えても一度に持つ量が増えないよう、
 * 直下のディレクトリ(ユーザーごと)ごとにまとめて返す。
 */
class UploadSourceScanner
{
    /**
     * @return Generator<int, array<string, array{size: int, mtime: int}>> 同期元からの相対パス(/区切り)をキーにしたまとまり
     */
    public function batches(string $source): Generator
    {
        // 0 件として返すと、同期元が外れていても同期が成功したことになる
        $entries = is_dir($source) ? scandir($source) : false;
        if ($entries === false) {
            throw new RuntimeException('Failed to read the upload source directory.');
        }

        sort($entries, SORT_STRING);
        $rootFiles = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $absolute = $source.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($absolute)) {
                $batch = $this->scanDirectory($absolute, $entry);
                if ($batch !== []) {
                    yield $batch;
                }

                continue;
            }

            $file = $this->stat($absolute);
            if ($file !== null) {
                $rootFiles[$entry] = $file;
            }
        }

        if ($rootFiles !== []) {
            yield $rootFiles;
        }
    }

    /**
     * @return array<string, array{size: int, mtime: int}>
     */
    private function scanDirectory(string $directory, string $relative): array
    {
        $batch = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $fileInfo) {
            if (! $fileInfo->isFile()) {
                continue;
            }

            $file = $this->stat($fileInfo->getPathname());
            if ($file === null) {
                continue;
            }

            $path = $relative.'/'.str_replace(DIRECTORY_SEPARATOR, '/', $iterator->getSubPathname());
            $batch[$path] = $file;
        }
        ksort($batch);

        return $batch;
    }

    /**
     * @return array{size: int, mtime: int}|null
     */
    private function stat(string $path): ?array
    {
        $size = @filesize($path);
        $mtime = @filemtime($path);

        return $size === false || $mtime === false ? null : ['size' => $size, 'mtime' => $mtime];
    }
}
