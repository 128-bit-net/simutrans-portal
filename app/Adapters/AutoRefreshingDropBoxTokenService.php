<?php

declare(strict_types=1);

namespace App\Adapters;

use Exception;
use GuzzleHttp\Client;

class AutoRefreshingDropBoxTokenService
{
    public function getToken(string $key, string $secret, string $refreshToken, ?float $timeout = null, ?float $connectTimeout = null): string
    {
        $client = new Client;
        $options = [
            'form_params' => [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
            ],
        ];
        if ($timeout !== null) {
            $options['timeout'] = $timeout;
            $options['connect_timeout'] = $connectTimeout ?? $timeout;
        }

        $response = $client->request('POST', sprintf('https://%s:%s@api.dropbox.com/oauth2/token', $key, $secret), $options);
        if ($response->getStatusCode() === 200) {
            /** @var array{access_token:string} */
            $data = json_decode((string) $response->getBody(), true);

            return $data['access_token'];
        }

        throw new Exception('get refresh token failed: '.$response->getBody());
    }
}
