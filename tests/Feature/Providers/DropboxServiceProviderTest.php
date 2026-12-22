<?php

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Actions\Backup\DropboxUploadGateway;
use App\Adapters\AutoRefreshingDropBoxTokenService;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Storage;
use Mockery;
use ReflectionProperty;
use Spatie\Dropbox\Client;
use Spatie\FlysystemDropbox\DropboxAdapter;
use Tests\Feature\TestCase;

/**
 * 差分同期のゲートウェイ専用のディスクだけが、Dropboxへの通信にタイムアウトを持つ。
 * 毎日のspatieバックアップが使う'dropbox'ディスクにタイムアウトを付けると、大きいzipの送信が途中で切れる。
 */
class DropboxServiceProviderTest extends TestCase
{
    public function test_the_upload_sync_disk_has_connect_and_transfer_timeouts_that_fit_the_run_budget(): void
    {
        $this->tokenService(expectedTimeouts: [20.0, 5.0]);

        $guzzle = $this->guzzleOf(DropboxUploadGateway::DISK);

        $this->assertSame(20.0, $guzzle->getConfig('timeout'));
        $this->assertSame(5.0, $guzzle->getConfig('connect_timeout'));
        // 1回の通信は、25秒の持ち時間(config/upload_backup.php)より短く切る
        $this->assertLessThan((int) config('upload_backup.max_duration_seconds'), $guzzle->getConfig('timeout'));
    }

    public function test_the_daily_backup_disk_keeps_no_timeout(): void
    {
        $this->tokenService(expectedTimeouts: [null, null]);

        $guzzle = $this->guzzleOf('dropbox');

        $this->assertNull($guzzle->getConfig('timeout'));
        $this->assertNull($guzzle->getConfig('connect_timeout'));
    }

    public function test_the_upload_sync_disk_retries_a_temporary_failure_only_once(): void
    {
        $this->tokenService(expectedTimeouts: [20.0, 5.0]);
        $guzzle = $this->guzzleOf(DropboxUploadGateway::DISK);
        $responses = new MockHandler([new Response(429), new Response(200), new Response(503), new Response(503), new Response(200)]);
        $handler = $guzzle->getConfig('handler');
        $this->assertInstanceOf(HandlerStack::class, $handler);
        $handler->setHandler($responses);

        $this->assertSame(200, $guzzle->request('POST', 'https://example.com')->getStatusCode());

        try {
            $guzzle->request('POST', 'https://example.com');
            $this->fail('2 回続けて失敗したら例外にする');
        } catch (ServerException) {
            // 2 回目の失敗で止まり、最後の応答は使われずに残る
            $this->assertCount(1, $responses);
        }
    }

    public function test_the_upload_sync_disk_does_not_retry_a_client_error(): void
    {
        $this->tokenService(expectedTimeouts: [20.0, 5.0]);
        $guzzle = $this->guzzleOf(DropboxUploadGateway::DISK);
        $responses = new MockHandler([new Response(409), new Response(200)]);
        $guzzle->getConfig('handler')->setHandler($responses);

        try {
            $guzzle->request('POST', 'https://example.com');
            $this->fail('再試行しない失敗は例外にする');
        } catch (ClientException) {
            $this->assertCount(1, $responses);
        }
    }

    /**
     * @param  array{float|null, float|null}  $expectedTimeouts  トークン取得の通信にも同じタイムアウトを渡す
     */
    private function tokenService(array $expectedTimeouts): void
    {
        foreach (['dropbox', DropboxUploadGateway::DISK] as $disk) {
            config(['filesystems.disks.'.$disk.'.appKey' => 'key', 'filesystems.disks.'.$disk.'.appSecret' => 'secret', 'filesystems.disks.'.$disk.'.refreshToken' => 'refresh']);
            Storage::forgetDisk($disk);
        }

        $this->mock(AutoRefreshingDropBoxTokenService::class, function ($mock) use ($expectedTimeouts): void {
            $mock->shouldReceive('getToken')->once()->with('key', 'secret', 'refresh', Mockery::on(fn (mixed $timeout): bool => $timeout === $expectedTimeouts[0]), Mockery::on(fn (mixed $timeout): bool => $timeout === $expectedTimeouts[1]))->andReturn('token');
        });
    }

    private function guzzleOf(string $disk): ClientInterface
    {
        $adapter = Storage::disk($disk)->getAdapter();
        $this->assertInstanceOf(DropboxAdapter::class, $adapter);
        $client = $adapter->getClient();
        $this->assertInstanceOf(Client::class, $client);

        $property = new ReflectionProperty(Client::class, 'client');

        return $property->getValue($client);
    }
}
