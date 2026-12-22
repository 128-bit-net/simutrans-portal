<?php

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Events\Discord\DiscordInviteCodeCreated;
use App\Listeners\Discord\OnDiscordInviteCodeCreated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use MarvinLabs\DiscordLogger\Contracts\DiscordWebHook;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use Tests\Feature\TestCase;

class DiscordLoggingTest extends TestCase
{
    #[TestWith(['discord_error', 'error'])]
    #[TestWith(['discord_notification', 'info'])]
    #[TestWith(['discord_invite', 'info'])]
    public function test_discordへ送れなくても呼び出し元の処理は止まらない(string $channel, string $level): void
    {
        config(['logging.channels.'.$channel.'.url' => 'http://127.0.0.1:1/webhook']);

        Log::channel($channel)->log($level, 'test');

        $this->addToAssertionCount(1);
    }

    public function test_バックアップの通知は失敗を呼び出し元に伝える(): void
    {
        config(['logging.channels.discord_backup.url' => 'http://127.0.0.1:1/webhook']);

        $this->expectException(\Throwable::class);

        Log::channel('discord_backup')->info('test');
    }

    public function test_discordの応答を待つ時間に上限がある(): void
    {
        $webHook = app(DiscordWebHook::class, ['url' => 'https://example.com']);
        $client = (new ReflectionProperty($webHook, 'http'))->getValue($webHook);

        $this->assertSame(5, $client->getConfig('timeout'));
        $this->assertSame(3, $client->getConfig('connect_timeout'));
    }

    public function test_招待リンクの生成は記録される(): void
    {
        Event::fake();

        Event::assertListening(DiscordInviteCodeCreated::class, OnDiscordInviteCodeCreated::class);
    }
}
