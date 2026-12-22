<?php

declare(strict_types=1);

namespace App\Providers;

use App\Adapters\AutoRefreshingDropBoxTokenService;
use GuzzleHttp\BodySummarizer;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Spatie\Dropbox\Client as DropboxClient;
use Spatie\FlysystemDropbox\DropboxAdapter;

class DropboxServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    #[\Override]
    public function register(): void {}

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // long term tokenが作れなくなっているので都度生成する
        // https://github.com/spatie/flysystem-dropbox/issues/86
        // extend に渡したクロージャの $this は FilesystemManager に差し替わる
        $retryingHandler = $this->retryingHandler(...);
        Storage::extend('dropbox', function ($app, array $config) use ($retryingHandler): FilesystemAdapter {
            $autoRefreshingDropBoxTokenService = $app->make(AutoRefreshingDropBoxTokenService::class);
            $timeout = isset($config['timeout']) ? (float) $config['timeout'] : null;
            $connectTimeout = isset($config['connectTimeout']) ? (float) $config['connectTimeout'] : null;
            $token = $autoRefreshingDropBoxTokenService->getToken(
                $config['appKey'],
                $config['appSecret'],
                $config['refreshToken'],
                $timeout,
                $connectTimeout,
            );
            // タイムアウトの指定があるディスクだけ、通信にタイムアウトと再試行回数を付ける。
            // 指定が無いディスクはspatieの既定(タイムアウトなし・再試行3回)で、毎日の大きいバックアップに影響しない
            $client = $timeout === null
                ? new DropboxClient($token)
                : new DropboxClient($token, new GuzzleClient([
                    'handler' => $retryingHandler(isset($config['retries']) ? (int) $config['retries'] : 3),
                    'timeout' => $timeout,
                    'connect_timeout' => $connectTimeout ?? $timeout,
                ]));
            $dropboxAdapter = new DropboxAdapter($client);
            $filesystem = new Filesystem($dropboxAdapter, ['case_sensitive' => false]);

            return new FilesystemAdapter($filesystem, $dropboxAdapter);
        });
    }

    /**
     * 接続の失敗・429・5xx を、間隔を空けて再試行する。回数以外は Spatie\Dropbox\Client の既定と同じ
     */
    private function retryingHandler(int $maxRetries): HandlerStack
    {
        $handler = HandlerStack::create();
        // エラーの文面に Dropbox の応答を長めに残す
        $handler->remove('http_errors');
        $handler->unshift(Middleware::httpErrors(new BodySummarizer(250)), 'http_errors');
        $handler->push(Middleware::retry(
            static fn (int $retries, RequestInterface $request, ?ResponseInterface $response, mixed $exception): bool => $retries < $maxRetries
                && ($exception instanceof ConnectException
                    || ($response instanceof ResponseInterface && ($response->getStatusCode() === 429 || $response->getStatusCode() >= 500))),
            static fn (int $retries): int => 2 ** $retries * 1000,
        ), 'retry');

        return $handler;
    }
}
