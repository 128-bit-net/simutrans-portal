<?php

declare(strict_types=1);

namespace App\Actions\DeadLink;

class GetHeaders
{
    // 無しで送ると、自動アクセスとして拒否するサイトがある
    private const string USER_AGENT = 'Mozilla/5.0 (compatible; SimutransPortal-LinkChecker/1.0)';

    public function __construct(
        private readonly NormalizeUrl $normalizeUrl,
    ) {}

    /**
     * @return array<string>|null 接続自体ができなかった場合は null
     */
    public function __invoke(string $url): ?array
    {
        $context = stream_context_create(['http' => ['timeout' => 5, 'user_agent' => self::USER_AGENT]]);
        $headers = @get_headers(($this->normalizeUrl)($url), false, $context);

        return $headers === false ? null : $headers;
    }
}
