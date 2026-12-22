<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\MarkdownService;
use Carbon\CarbonImmutable;
use GuzzleHttp\Client;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use MarvinLabs\DiscordLogger\Contracts\DiscordWebHook;
use MarvinLabs\DiscordLogger\Discord\GuzzleWebHook;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    #[\Override]
    public function register(): void
    {
        // 既定では待ち時間に上限が無く、Discord が応答しない間、記事の保存などの処理も止まる
        $this->app->bind(DiscordWebHook::class, fn (Application $app, array $params): DiscordWebHook => new GuzzleWebHook(
            new Client(['connect_timeout' => 3, 'timeout' => 5]),
            $params['url'],
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Date::use(CarbonImmutable::class);
        Model::shouldBeStrict(! App::isProduction());
        $this->registerMarkdownBladeDirective();
        $this->registerSlowQueryLogging();
    }

    private function registerMarkdownBladeDirective(): void
    {
        Blade::directive(
            'markdown',
            fn (string $expression): string => sprintf(
                '<?php echo app('.MarkdownService::class.'::class)->toEscapedHTML(%s); ?>',
                $expression
            )
        );
    }

    private function registerSlowQueryLogging(): void
    {
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'select')) {
                if ($query->time > 1000) {
                    Log::channel('slowquery')->warning('over 1sec', [
                        'sql' => $query->sql,
                        'bindings' => $query->bindings,
                        'time' => $query->time,
                    ]);

                    return;
                }

                if ($query->time > 100) {
                    Log::channel('slowquery')->info('over 100ms', [
                        'sql' => $query->sql,
                        'bindings' => $query->bindings,
                        'time' => $query->time,
                    ]);

                    return;
                }
            }
        });
    }
}
