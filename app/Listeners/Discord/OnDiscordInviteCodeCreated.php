<?php

declare(strict_types=1);

namespace App\Listeners\Discord;

use App\Events\Discord\DiscordInviteCodeCreated;
use Illuminate\Log\Logger;

class OnDiscordInviteCodeCreated
{
    public function __construct(private Logger $logger) {}

    public function handle(DiscordInviteCodeCreated $discordInviteCodeCreated): void
    {
        // Discord にも送るので、訪問者の IP アドレスなどは含めない
        $this->logger->channel('invite')->info('Discord招待リンク生成');
    }
}
