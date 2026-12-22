<?php

declare(strict_types=1);

namespace App\Repositories\Attachment;

use App\Models\Attachment\FileInfo;

class FileInfoRepository
{
    public function __construct(private FileInfo $model) {}

    /**
     * @param  array<mixed>  $search
     * @param  array<mixed>  $data
     */
    public function updateOrCreate(array $search, array $data = []): FileInfo
    {
        return $this->model->updateOrCreate($search, $data);
    }
}
