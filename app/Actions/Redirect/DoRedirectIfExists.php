<?php

declare(strict_types=1);

namespace App\Actions\Redirect;

use App\Repositories\RedirectRepository;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;

class DoRedirectIfExists
{
    public function __construct(
        private RedirectRepository $redirectRepository,
    ) {}

    public function __invoke(string $url): RedirectResponse
    {
        $path = $this->getRelativePath($url);
        $redirect = $this->redirectRepository->findOrFailByPath($path);
        logger(sprintf('[DoRedirectIfExists]: %s -> %s', $redirect->from, $redirect->to));

        // 記事 URL は元に戻せるので、ブラウザに転送を覚えさせない（覚えると戻したときに循環する）
        return redirect($redirect->to, Response::HTTP_MOVED_PERMANENTLY, ['Cache-Control' => 'no-cache']);
    }

    private function getRelativePath(string $fullUrl): string
    {
        return str_replace(Config::string('app.url'), '', $fullUrl);
    }
}
