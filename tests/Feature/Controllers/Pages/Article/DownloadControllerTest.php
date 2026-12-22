<?php

declare(strict_types=1);

namespace Tests\Feature\Controllers\Pages\Article;

use App\Models\Article;
use App\Models\Attachment;
use App\Models\Contents\AddonIntroductionContent;
use App\Models\Contents\AddonPostContent;
use Tests\Feature\TestCase;

class DownloadControllerTest extends TestCase
{
    public function test_未公開記事はダウンロードできない(): void
    {
        $attachment = Attachment::factory()->create();
        $article = Article::factory()->draft()->addonPost($attachment)->create();

        $testResponse = $this->get(route('articles.download', ['article' => $article]));

        $testResponse->assertNotFound();
    }

    public function test_未公開記事のコンバージョンはリダイレクトされない(): void
    {
        $article = Article::factory()->draft()->addonIntroduction()->create();

        $testResponse = $this->get(route('articles.conversion', ['article' => $article]));

        $testResponse->assertNotFound();
    }

    public function test_公開記事のコンバージョンはリダイレクトされる(): void
    {
        $article = Article::factory()->publish()->addonIntroduction()->create();

        $testResponse = $this->get(route('articles.conversion', ['article' => $article]));

        $testResponse->assertRedirect($article->contents->link);
    }

    public function test_ファイルやリンク先が無ければ記事へ戻れる404を返す(): void
    {
        $post = $this->createAddonPost();
        $post->update(['contents' => new AddonPostContent(['file' => null])]);
        $introduction = $this->createAddonIntroduction();
        $introduction->update(['contents' => new AddonIntroductionContent(['link' => ''])]);

        $this->get(route('articles.download', ['article' => $post]))
            ->assertNotFound()->assertSee($post->title)->assertSee($post->showUrl());
        $this->get(route('articles.conversion', ['article' => $introduction]))
            ->assertNotFound()->assertSee($introduction->showUrl());
    }

    public function test_入手先への_hea_d_は_cvを数えない(): void
    {
        $article = $this->createAddonIntroduction();
        $url = '/articles/'.$article->id.'/conversion';

        $this->call('HEAD', $url)->assertRedirect();
        $this->assertDatabaseMissing('conversion_counts', ['article_id' => $article->id]);

        $this->get($url)->assertRedirect();
        $this->assertDatabaseHas('conversion_counts', ['article_id' => $article->id]);
    }
}
