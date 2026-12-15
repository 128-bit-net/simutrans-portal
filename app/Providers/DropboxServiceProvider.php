<?php

declare(strict_types=1);

namespace App\Providers;

use App\Adapters\AutoRefreshingDropBoxTokenService;
use GrahamCampbell\GuzzleFactory\GuzzleFactory;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Filesystem;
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
        Storage::extend('dropbox', function ($app, array $config): FilesystemAdapter {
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
                    'handler' => GuzzleFactory::handler(retries: isset($config['retries']) ? (int) $config['retries'] : null),
                    'timeout' => $timeout,
                    'connect_timeout' => $connectTimeout ?? $timeout,
                ]));
            $dropboxAdapter = new DropboxAdapter($client);
            $filesystem = new Filesystem($dropboxAdapter, ['case_sensitive' => false]);

            return new FilesystemAdapter($filesystem, $dropboxAdapter);
        });
    }
}
