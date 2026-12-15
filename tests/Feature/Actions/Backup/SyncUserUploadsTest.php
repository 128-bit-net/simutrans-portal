<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\Backup;

use App\Actions\Backup\SyncUploadsToDropbox;
use App\Actions\Backup\SyncUploadsToLocal;
use App\Actions\Backup\SyncUserUploads;
use App\Actions\Backup\UploadBackupHealth;
use App\Actions\Backup\UploadSyncResult;
use Closure;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Mockery;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\Feature\TestCase;

class SyncUserUploadsTest extends TestCase
{
    /** @var list<array{event:string, context:array<string,mixed>}> */
    private array $records = [];

    /** @var list<string> */
    private array $successfulDestinations = [];

    /** @var list<string> */
    private array $attempted = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(UploadBackupHealth::class)->shouldReceive('recordSuccess')->andReturnUsing(function (string $label): void {
            $this->successfulDestinations[] = $label;
        });
        $this->travelTo(now()->setSecond(0));
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->andReturnUsing(function (string $event, array $context): void {
            $this->records[] = ['event' => $event, 'context' => $context];
        });
        Log::shouldReceive('channel')->with('backup-sync')->andReturn($logger);
    }

    public function test_success_records_health_logs_and_sums_transferred_for_both_destinations(): void
    {
        $this->destinations(new UploadSyncResult(3, 0, true, [], 2), new UploadSyncResult(4, 0, true));

        $this->assertSame(7, app(SyncUserUploads::class)());

        $this->assertSame(['dropbox', 'local_backup'], $this->successfulDestinations);
        $this->assertSame(['started', 'finished', 'started', 'finished'], array_column($this->records, 'event'));
        $runIds = array_unique(array_column(array_column($this->records, 'context'), 'run_id'));
        $this->assertCount(1, $runIds);
        $finished = $this->records[1]['context'];
        $this->assertSame('dropbox', $finished['destination']);
        $this->assertSame('success', $finished['status']);
        $this->assertSame(3, $finished['transferred']);
        $this->assertSame(2, $finished['adopted']);
        $this->assertGreaterThanOrEqual(0, $finished['elapsed_seconds']);
        $this->assertSame('local_backup', $this->records[3]['context']['destination']);
    }

    public function test_destination_order_alternates_between_runs(): void
    {
        $this->destinations(new UploadSyncResult(0, 0, true), new UploadSyncResult(0, 0, true));
        app(SyncUserUploads::class)();
        $this->assertSame(['dropbox', 'local_backup'], $this->attempted);

        $this->attempted = [];
        $this->travelTo(now()->setSecond(1));
        app(SyncUserUploads::class)();
        $this->assertSame(['local_backup', 'dropbox'], $this->attempted);
    }

    public function test_time_limit_is_normal_and_does_not_record_success(): void
    {
        $this->destinations(new UploadSyncResult(2, 0, false), new UploadSyncResult(0, 0, true));

        $this->assertSame(2, app(SyncUserUploads::class)());

        $this->assertSame(['local_backup'], $this->successfulDestinations);
        $this->assertSame('duration_limit', $this->records[1]['context']['status']);
    }

    public function test_file_failures_fail_the_run_but_the_other_destination_still_runs(): void
    {
        $this->destinations(new UploadSyncResult(1, 2, false, ['BadRequest:path'], 0, ['1/a.txt', '1/b.txt']), new UploadSyncResult(5, 0, true));

        $exception = $this->assertRunFails();

        $this->assertStringContainsString('dropbox', $exception->getMessage());
        $this->assertStringNotContainsString('local_backup', $exception->getMessage());
        $this->assertSame(['local_backup'], $this->successfulDestinations);
        $this->assertSame('failed', $this->records[1]['context']['status']);
        $this->assertSame(['BadRequest:path'], $this->records[1]['context']['failure_codes']);
        // 失敗したファイルを特定できるように、相対パスをログに残す
        $this->assertSame(['1/a.txt', '1/b.txt'], $this->records[1]['context']['failed_paths']);
    }

    public function test_exception_in_a_destination_is_logged_without_its_message_and_other_destination_still_runs(): void
    {
        $this->destinations(new RuntimeException('secret-token'), new UploadSyncResult(5, 0, true));

        $this->assertRunFails();

        $this->assertSame(['local_backup'], $this->successfulDestinations);
        $this->assertSame('failed', $this->records[1]['context']['status']);
        $this->assertSame(RuntimeException::class, $this->records[1]['context']['exception_class']);
        $this->assertStringNotContainsString('secret', json_encode($this->records, JSON_THROW_ON_ERROR));
    }

    public function test_both_failures_are_reported_after_all_attempts(): void
    {
        $this->destinations(new RuntimeException('x'), new RuntimeException('y'));

        $exception = $this->assertRunFails();

        $this->assertStringContainsString('dropbox, local_backup', $exception->getMessage());
        $this->assertSame([], $this->successfulDestinations);
        $this->assertCount(4, $this->records);
    }

    public function test_health_recording_failure_is_not_suppressed_and_other_destination_is_attempted(): void
    {
        Exceptions::fake();
        $this->mock(UploadBackupHealth::class)->shouldReceive('recordSuccess')->twice()->andThrow(new RuntimeException('secret-token'));
        $this->destinations(new UploadSyncResult(0, 0, true), new UploadSyncResult(0, 0, true));

        $exception = $this->assertRunFails();

        $this->assertStringContainsString('dropbox, local_backup', $exception->getMessage());
        $this->assertSame(['dropbox', 'local_backup'], $this->attempted);
        Exceptions::assertReportedCount(2);
    }

    public function test_logger_failure_does_not_interrupt_backups(): void
    {
        Log::shouldReceive('channel')->with('backup-sync')->andThrow(new RuntimeException('secret-token'));
        $this->destinations(new UploadSyncResult(1, 0, true), new UploadSyncResult(1, 0, true));

        $this->assertSame(2, app(SyncUserUploads::class)());
    }

    public function test_each_destination_gets_its_own_time_budget_from_config(): void
    {
        config(['upload_backup.max_duration_seconds' => 25]);
        $expiredResults = [];
        $this->mock(SyncUploadsToDropbox::class)->shouldReceive('__invoke')->once()->andReturnUsing(function (Closure $expired) use (&$expiredResults): UploadSyncResult {
            $expiredResults[] = $expired();

            return new UploadSyncResult(0, 0, true);
        });
        $this->mock(SyncUploadsToLocal::class)->shouldReceive('__invoke')->once()->andReturnUsing(function (Closure $expired) use (&$expiredResults): UploadSyncResult {
            $expiredResults[] = $expired();

            return new UploadSyncResult(0, 0, true);
        });

        app(SyncUserUploads::class)();

        $this->assertSame([false, false], $expiredResults);
    }

    public function test_daily_diagnostics_retention_is_seven_days(): void
    {
        $this->assertSame('daily', config('logging.channels.backup-sync.driver'));
        $this->assertSame(7, config('logging.channels.backup-sync.days'));
        $this->assertSame(storage_path('logs/backup-sync.log'), config('logging.channels.backup-sync.path'));
    }

    private function destinations(RuntimeException|UploadSyncResult $dropbox, RuntimeException|UploadSyncResult $local): void
    {
        foreach (['dropbox' => [SyncUploadsToDropbox::class, $dropbox], 'local_backup' => [SyncUploadsToLocal::class, $local]] as $label => [$class, $outcome]) {
            $this->mock($class)->shouldReceive('__invoke')->andReturnUsing(function () use ($label, $outcome): UploadSyncResult {
                $this->attempted[] = $label;
                if ($outcome instanceof RuntimeException) {
                    throw $outcome;
                }

                return $outcome;
            });
        }
    }

    private function assertRunFails(): RuntimeException
    {
        try {
            app(SyncUserUploads::class)();
            $this->fail('Expected backup failure.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('secret', $exception->getMessage());
            $this->assertStringContainsString('[run_id='.$this->records[0]['context']['run_id'].']', $exception->getMessage());

            return $exception;
        }
    }
}
