<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\UploadBackupFile;
use Illuminate\Support\Collection;

class UploadBackupFileRepository
{
    public function __construct(private readonly UploadBackupFile $model) {}

    /**
     * @param  list<string>  $paths
     * @return Collection<string, UploadBackupFile> パスをキーにした台帳の行
     */
    public function findByPaths(array $paths): Collection
    {
        /** @var Collection<string, UploadBackupFile> $rows */
        $rows = new Collection;
        foreach (array_chunk($paths, 500) as $chunk) {
            foreach ($this->model->newQuery()->whereIn('path', $chunk)->get() as $row) {
                $rows->put($row->path, $row);
            }
        }

        return $rows;
    }

    /**
     * 送信が完了したことを記録する。分割アップロードの途中経過は消す。
     */
    public function markSynced(string $path, int $size, int $mtime): void
    {
        $this->model->newQuery()->updateOrCreate(['path' => $path], [
            'synced_size' => $size,
            'synced_mtime' => $mtime,
            'session_id' => null,
            'session_offset' => 0,
            'session_size' => null,
            'session_mtime' => null,
        ]);
    }

    /**
     * 分割アップロードの途中経過を記録する。送信済みの内容(synced_*)は、送り直しが終わるまで残す。
     */
    public function saveSession(string $path, string $sessionId, int $offset, int $size, int $mtime): void
    {
        $this->model->newQuery()->updateOrCreate(['path' => $path], [
            'session_id' => $sessionId,
            'session_offset' => $offset,
            'session_size' => $size,
            'session_mtime' => $mtime,
        ]);
    }

    public function clearSession(string $path): void
    {
        $this->model->newQuery()->where('path', $path)->update([
            'session_id' => null,
            'session_offset' => 0,
            'session_size' => null,
            'session_mtime' => null,
        ]);
    }
}
