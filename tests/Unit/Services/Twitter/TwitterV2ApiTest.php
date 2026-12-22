<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Twitter;

use App\Models\OauthToken;
use App\Repositories\OauthTokenRepository;
use App\Services\Twitter\Exceptions\PKCETokenRefreshFailedException;
use App\Services\Twitter\PKCEService;
use App\Services\Twitter\TwitterV2Api;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mockery\MockInterface;
use Tests\Unit\TestCase;

class TwitterV2ApiTest extends TestCase
{
    public function test_トークンの更新に失敗してもトークンは消さない(): void
    {
        $token = new OauthToken(['access_token' => 'a', 'refresh_token' => 'r', 'expired_at' => now()->subDay()]);
        $repository = $this->mock(OauthTokenRepository::class, function (MockInterface $mock) use ($token): void {
            $mock->expects()->getToken('twitter')->andReturn($token);
            $mock->shouldNotReceive('delete');
        });
        $service = $this->mock(PKCEService::class, function (MockInterface $mock) use ($token): void {
            $mock->expects()->refreshToken($token)
                ->andThrow(new ClientException('Too Many Requests', new Request('POST', 'token'), new Response(429)));
            $mock->shouldNotReceive('revokeToken');
        });

        $this->expectException(PKCETokenRefreshFailedException::class);

        (new TwitterV2Api('key', 'secret', 'bearer', $repository, $service))->applyPKCEToken();
    }
}
