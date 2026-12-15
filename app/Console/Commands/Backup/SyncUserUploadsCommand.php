<?php

declare(strict_types=1);

namespace App\Console\Commands\Backup;

use App\Actions\Backup\SyncUploadsDigestTracker;
use App\Actions\Backup\SyncUserUploads;
use Illuminate\Console\Command;
use Throwable;

class SyncUserUploadsCommand extends Command
{
    protected $signature = 'backup:sync-uploads';

    protected $description = 'ユーザーアップロードファイル(storage/app/public/user)をDropbox・ローカルへ差分同期する(Dropboxは分割アップロードで続きから送る)';

    public function handle(SyncUserUploads $syncUserUploads, SyncUploadsDigestTracker $digest): int
    {
        try {
            $digest->recordTransferred($syncUserUploads());
        } catch (Throwable $throwable) {
            $digest->recordError();
            report($throwable);
            $this->error($throwable->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
