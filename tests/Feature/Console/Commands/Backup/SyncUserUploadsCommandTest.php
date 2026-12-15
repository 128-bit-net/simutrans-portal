<?php

declare(strict_types=1);

namespace Tests\Feature\Console\Commands\Backup;

use App\Actions\Backup\SyncUploadsDigestTracker;
use App\Actions\Backup\SyncUserUploads;
use App\Console\Commands\Backup\SyncUserUploadsCommand;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Feature\TestCase;

class SyncUserUploadsCommandTest extends TestCase
{
    public function test_command_runs_successfully(): void
    {
        $this->mock(SyncUserUploads::class, function (MockInterface $mock): void {
            $mock->expects('__invoke')->once()->andReturn(5);
        });

        $this->artisan('backup:sync-uploads')->assertSuccessful();
    }

    public function test_command_fails_when_exception_thrown(): void
    {
        Exceptions::fake();
        $this->mock(SyncUserUploads::class, function (MockInterface $mock): void {
            $mock->expects('__invoke')
                ->once()
                ->andThrow(new RuntimeException('upload sync failed'));
        });

        $this->artisan('backup:sync-uploads')->assertFailed();
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_failure_records_digest_error_and_is_reported(): void
    {
        Exceptions::fake();
        Cache::flush();
        $this->mock(SyncUserUploads::class)->expects('__invoke')->once()->andThrow(new RuntimeException('Upload backup synchronization failed.'));

        $this->artisan('backup:sync-uploads')->assertFailed();

        $this->assertSame(1, app(SyncUploadsDigestTracker::class)->errorsOn(now()->toDateString()));
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_transferred_count_is_added_to_the_daily_digest(): void
    {
        Cache::flush();
        $this->mock(SyncUserUploads::class)->expects('__invoke')->once()->andReturn(5);

        $this->artisan('backup:sync-uploads')->assertSuccessful();

        $this->assertSame(5, app(SyncUploadsDigestTracker::class)->transferredOn(now()->toDateString()));
    }

    public function test_command_signature_is_correct(): void
    {
        $command = $this->app->make(SyncUserUploadsCommand::class);

        $this->assertEquals('backup:sync-uploads', $command->getName());
    }

    public function test_command_description_exists(): void
    {
        $command = $this->app->make(SyncUserUploadsCommand::class);

        $this->assertNotEmpty($command->getDescription());
    }
}
