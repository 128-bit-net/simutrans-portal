<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pages\Article;

use App\Actions\FrontArticle\ConversionAction;
use App\Actions\FrontArticle\DownloadAction;
use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Contents\AddonIntroductionContent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class DownloadController extends Controller
{
    public function download(Request $request, Article $article, DownloadAction $downloadAction): StreamedResponse
    {
        if (Gate::denies('download', $article)) {
            if ($article->is_publish && $article->is_addon_post) {
                $this->abortSourceMissing($article);
            }

            abort(404);
        }

        // GET ルートは HEAD にも応答する。本文を返さない HEAD では CV を数えない
        try {
            return $downloadAction($article, Auth::user(), ! $request->isMethod('HEAD'));
        } catch (NotFoundHttpException) {
            $this->abortSourceMissing($article);
        }
    }

    public function conversion(Request $request, Article $article, ConversionAction $conversionAction): RedirectResponse
    {
        if (Gate::denies('conversion', $article)) {
            abort(404);
        }

        // download と同じく、HEAD では CV を数えない
        if (! $request->isMethod('HEAD')) {
            $conversionAction($article, Auth::user());
        }

        if ($article->contents instanceof AddonIntroductionContent && $article->contents->link) {
            return redirect($article->contents->link, Response::HTTP_FOUND);
        }

        $this->abortSourceMissing($article);
    }

    /**
     * 公開中の記事なのにファイルや入手先が無いとき。元の記事に戻れる 404 を返す
     */
    private function abortSourceMissing(Article $article): never
    {
        abort(response()->view('errors.source-missing', ['article' => $article], 404));
    }
}
