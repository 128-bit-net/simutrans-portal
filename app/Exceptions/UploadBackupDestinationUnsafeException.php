<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * アップロードの同期先がDBバックアップのフォルダの中にある。
 * そのまま送ると backup:clean に削除され、台帳は送信済みのままなので送り直されない。
 */
class UploadBackupDestinationUnsafeException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The Dropbox destination for uploads must be outside the database backup folder. Check UPLOAD_BACKUP_DROPBOX_PATH and APP_NAME.');
    }
}
