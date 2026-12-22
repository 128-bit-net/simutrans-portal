<?php

declare(strict_types=1);

namespace Tests\Feature\Controllers\Pages;

use App\Models\Article;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\TagRepository;
use Tests\Feature\TestCase;

class TagControllerTest extends TestCase
{
    public function test_tags(): void
    {
        $testResponse = $this->get(route('tags.index'));

        $testResponse->assertOk();
    }

    public function test_tag(): void
    {
        $tag = Tag::factory()->create();
        $testResponse = $this->get(route('tags.show', ['tag' => $tag]));

        $testResponse->assertOk();
    }

    public function test_一覧の件数は公開中の記事だけを数える(): void
    {
        $tag = Tag::factory()->create();
        $hidden = Tag::factory()->create();
        $withdrawn = User::factory()->create();
        Article::factory()->publish()->create()->tags()->attach($tag);
        Article::factory()->draft()->create()->tags()->attach([$tag->id, $hidden->id]);
        Article::factory()->publish()->for($withdrawn)->create()->tags()->attach($tag);
        tap(Article::factory()->publish()->create(), fn (Article $article) => $article->tags()->attach($tag))->delete();
        $withdrawn->delete();

        $tags = app(TagRepository::class)->getForList();

        $this->assertSame([$tag->id], $tags->pluck('id')->all());
        $this->assertSame(1, (int) $tags[0]->articles_count);
    }
}
