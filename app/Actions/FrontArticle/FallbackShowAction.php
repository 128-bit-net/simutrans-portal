<?php

declare(strict_types=1);

namespace App\Actions\FrontArticle;

use App\Models\Article;
use Illuminate\Http\RedirectResponse;

class FallbackShowAction
{
    /**
     * 転送先の URL に投稿者名と記事 URL が入るので、公開中の記事だけを案内する
     */
    public function __invoke(int|string $slugOrId): RedirectResponse
    {
        $article = is_numeric($slugOrId)
            ? Article::active()->findOrFail($slugOrId)
            : Article::active()->slug($slugOrId)->orderBy('id', 'asc')->firstOrFail();

        return redirect($article->showUrl(), 302);
    }
}
