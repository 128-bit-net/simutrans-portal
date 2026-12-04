<?php

declare(strict_types=1);

namespace App\Actions\Purge;

use App\Console\Commands\Attachment\StripImageMetadataCommand;
use App\Models\Attachment;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * 添付を1件、ファイル（原本・サムネイル・撮影情報を消す前の退避）ごと物理削除する。
 *
 * 通常の削除（Attachment::deleting）はファイルの削除に失敗しても行を消すが、ここでは失敗したら行を残して例外にする。
 * 行が残っていれば次回の実行でやり直せるが、行を消した後ではファイルを探す手がかりが無くなるため。
 */
final class PurgeAttachment
{
    public function __invoke(Attachment $attachment): void
    {
        $publicDisk = $attachment->getPublicDisk();
        $this->deleteFile($publicDisk, $attachment->path, $attachment);
        $this->deleteFile($publicDisk, $attachment->thumbnail_path, $attachment);
        $this->deleteFile(
            Storage::disk('local'),
            StripImageMetadataCommand::BACKUP_DIRECTORY.'/'.$attachment->path,
            $attachment,
        );

        DB::transaction(function () use ($attachment): void {
            DB::table('file_infos')->where('attachment_id', $attachment->id)->delete();
            $attachment->delete();
        });
    }

    private function deleteFile(Filesystem $filesystem, ?string $path, Attachment $attachment): void
    {
        if ($path === null || $path === '' || ! $filesystem->exists($path)) {
            return;
        }

        if (! $filesystem->delete($path)) {
            throw new RuntimeException(sprintf('添付ファイルを削除できません: attachment_id=%d', $attachment->id));
        }
    }
}
