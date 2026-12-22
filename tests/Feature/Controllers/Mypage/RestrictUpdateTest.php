<?php

declare(strict_types=1);

namespace Tests\Feature\Controllers\Mypage;

use App\Enums\ControllOptionKey;
use App\Models\Article;
use App\Models\ControllOption;
use App\Models\Tag;
use App\Models\User;
use Tests\Feature\TestCase;

/**
 * 更新の制限は、画面の URL と API のどちらから送っても効く。
 */
class RestrictUpdateTest extends TestCase
{
    public function test_記事の更新を制限中はどの経路でも保存できない(): void
    {
        ControllOption::updateOrCreate(['key' => ControllOptionKey::ArticleUpdate], ['value' => false]);
        $user = User::factory()->create();
        $article = Article::factory()->for($user)->create();
        $this->actingAs($user);

        foreach (['/api/v2/articles', '/mypage/articles/create', '/api/v2/articles/'.$article->id, '/mypage/articles/edit/'.$article->id] as $url) {
            $this->postJson($url)->assertForbidden();
        }
    }

    public function test_タグの更新を制限中はどの経路でも保存できない(): void
    {
        ControllOption::updateOrCreate(['key' => ControllOptionKey::TagUpdate], ['value' => false]);
        $tag = Tag::factory()->create();
        $this->actingAs(User::factory()->create());

        foreach (['/api/v2/tags', '/mypage/tags', '/api/v2/tags/'.$tag->id, '/mypage/tags/'.$tag->id] as $url) {
            $this->postJson($url)->assertForbidden();
        }
    }
}
