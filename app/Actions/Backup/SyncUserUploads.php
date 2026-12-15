<?php

declare(strict_types=1);

namespace App\Actions\Backup;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SyncUserUploads
{
    public function __construct(
        private readonly SyncUploadsToDropbox $dropbox,
        private readonly SyncUploadsToLocal $local,
        private readonly UploadBackupHealth $health,
    ) {}

    /**
     * @return int この実行で送信・複製を終えたファイルの数
     */
    public function __invoke(): int
    {
        $transferred = 0;
        $failures = [];
        $runId = (string) Str::uuid();

        foreach ($this->destinations() as $label => $destination) {
            $result = $this->syncTo($destination, $label, $runId);
            if (! $result instanceof UploadSyncResult) {
                $failures[] = $label;

                continue;
            }

            $transferred += $result->transferred;
            if ($result->failed > 0) {
                $failures[] = $label;
            } elseif ($result->complete && ! $this->recordSuccess($label)) {
                $failures[] = $label;
            }
        }

        if ($failures !== []) {
            throw new RuntimeException('Upload backup synchronization failed [run_id='.$runId.']: '.implode(', ', $failures));
        }

        return $transferred;
    }

    /**
     * dropboxとlocal_backupを毎回固定順で実行すると、時間切れが続く間
     * 後者に一切進捗が回らなくなる。実行のたびに順序を入れ替え、両宛先に
     * 交互に転送機会を与える。
     *
     * @return array<string, SyncUploadsToDropbox|SyncUploadsToLocal>
     */
    private function destinations(): array
    {
        $destinations = [
            'dropbox' => $this->dropbox,
            'local_backup' => $this->local,
        ];

        if (now()->second % 2 === 1) {
            $destinations = array_reverse($destinations, true);
        }

        return $destinations;
    }

    private function recordSuccess(string $label): bool
    {
        try {
            $this->health->recordSuccess($label);

            return true;
        } catch (Throwable $throwable) {
            report($throwable);

            return false;
        }
    }

    /**
     * 例外は握りつぶさず結果に落とす。1つの宛先が壊れても、もう1つの宛先は続ける。
     */
    private function syncTo(SyncUploadsToDropbox|SyncUploadsToLocal $destination, string $label, string $runId): ?UploadSyncResult
    {
        $started = hrtime(true);
        $deadline = $started + (max(1, (int) config('upload_backup.max_duration_seconds')) * 1_000_000_000);
        $context = ['run_id' => $runId, 'destination' => $label, 'started_at' => now()->toIso8601String()];
        $this->log('started', $context);

        $result = null;
        $exceptionClass = null;
        try {
            $result = $destination(fn (): bool => hrtime(true) >= $deadline);
            $status = match (true) {
                $result->failed > 0 => 'failed',
                $result->complete => 'success',
                default => 'duration_limit',
            };
        } catch (Throwable $throwable) {
            $status = 'failed';
            $exceptionClass = $throwable::class;
        }

        $this->log('finished', $context + [
            'elapsed_seconds' => (hrtime(true) - $started) / 1e9,
            'status' => $status,
            'exception_class' => $exceptionClass,
            'transferred' => $result?->transferred,
            'adopted' => $result?->adopted,
            'failed' => $result?->failed,
            'failure_codes' => $result?->failureCodes,
            'failed_paths' => $result?->failedPaths,
        ]);

        return $result;
    }

    /** @param array<string, mixed> $context */
    private function log(string $event, array $context): void
    {
        try {
            Log::channel('backup-sync')->info($event, $context);
        } catch (Throwable) {
        }
    }
}
