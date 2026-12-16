<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\TestCase;

/**
 * DBバックアップの掃除(backup:clean)は、バックアップのフォルダ配下のzipをすべて古いバックアップとみなす。
 * アップロードの同期先がその中にあると、アドオンのzipが消える。
 */
class UploadBackupDestinationCleanupTest extends TestCase
{
    public function test_backup_cleanup_keeps_uploaded_zip_files_on_dropbox(): void
    {
        Notification::fake();
        $dropbox = Storage::fake('dropbox');
        Storage::fake('local_backup');
        $name = config('backup.backup.name');
        $oldBackup = $name.'/'.now()->subDays(9)->format('Y-m-d-H-i-s').'.zip';
        $newestBackup = $name.'/'.now()->subDays(8)->format('Y-m-d-H-i-s').'.zip';
        $upload = trim((string) config('upload_backup.dropbox_path'), '/').'/1/addon.zip';
        foreach ([$oldBackup, $newestBackup, $upload] as $path) {
            $dropbox->put($path, 'zip');
        }
        touch($dropbox->path($upload), now()->subDays(10)->getTimestamp());

        $this->artisan('backup:clean')->assertSuccessful();

        // 掃除が実際に走ったことを、古いDBバックアップが消えることで確かめる
        $dropbox->assertMissing($oldBackup);
        $dropbox->assertExists($upload);
    }

    public function test_local_copy_of_uploads_is_outside_the_backup_folder(): void
    {
        $backupFolder = str_replace('\\', '/', config('filesystems.disks.local_backup.root').'/'.config('backup.backup.name'));
        $copy = str_replace('\\', '/', (string) config('upload_backup.local_backup'));

        $this->assertNotSame($backupFolder, $copy);
        $this->assertStringStartsNotWith($backupFolder.'/', $copy);
    }
}
