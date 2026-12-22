<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Front\MetaOgpService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
    public function __construct(
        private readonly MetaOgpService $metaOgpService,
    ) {}

    public function showLogin(Request $request): RedirectResponse|View
    {
        $returnUrl = $this->returnUrl($request);

        if (Auth::check()) {
            return $returnUrl === null ? to_route('mypage.index') : redirect($returnUrl);
        }

        // ログイン（二要素認証を含む）の後の移動先は Fortify が intended から決める
        if ($returnUrl !== null) {
            redirect()->setIntendedUrl($returnUrl);
        }

        return view('auth.login', [
            'meta' => $this->metaOgpService->mypageLogin(),
        ]);
    }

    /**
     * ログイン後の戻り先。このサイトの中のパスだけを受け付け、外部サイトへは移動させない
     */
    private function returnUrl(Request $request): ?string
    {
        $path = $request->query('redirect');

        return is_string($path) && preg_match('~\A/(?![/\\\\])[^\x00-\x20\x7F\\\\]*\z~', $path) === 1
            ? url('/').$path
            : null;
    }
}
