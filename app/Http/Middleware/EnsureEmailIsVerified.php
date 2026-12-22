<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified as Middleware;
use Illuminate\Contracts\Auth\MustVerifyEmail;

class EnsureEmailIsVerified extends Middleware
{
    /**
     * API の応答は、画面が確認ページへ案内できるよう日本語の文と code を返す。画面への移動は Laravel の動作のまま
     */
    #[\Override]
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        $user = $request->user();

        if ($request->expectsJson() && $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            abort(response()->json([
                'message' => 'メールアドレスの確認が済んでいないため、この操作はできません。',
                'code' => 'email_unverified',
            ], 403));
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
