<?php

declare(strict_types=1);

namespace Tests\Feature\Controllers\Pages\Article;

use App\Enums\ArticlePostType;
use App\Enums\ArticleStatus;
use App\Enums\CategoryType;
use App\Models\Article;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Repositories\Article\SimilarAddonRepository;
use App\Services\Front\SimilarAddonFinder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Tests\Feature\TestCase;

/**
 * 記事詳細の「似ているアドオン」（SimilarAddonFinder）
 *
 * 除く記事には元の記事と同じタイトル（一番近い）を付け、条件を外すと先頭に出てテストが落ちるようにする。
 */
class SimilarAddonsTest extends TestCase
{
    private const string TITLE = '東京地下鉄1000系セット';

    private Category $pak128;

    private Category $pak64;

    private Category $pakAny;

    private Category $trains;

    private Category $buildings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pak128 = $this->category(CategoryType::Pak, '128');
        $this->pak64 = $this->category(CategoryType::Pak, '64');
        $this->pakAny = $this->category(CategoryType::Pak, 'any');
        $this->trains = $this->category(CategoryType::Addon, 'trains');
        $this->buildings = $this->category(CategoryType::Addon, 'buildings');
    }

    public function test_ほかの作者の似たアドオンをタイトルの近い順に3件まで返す(): void
    {
        $source = $this->addon(self::TITLE);
        // Jaccard: 改 0.92、2000系 0.69、東京地下鉄セット 0.5、東京の地下鉄車両 0.2（下限ちょうど）
        $third = $this->addon('東京地下鉄セット');
        $first = $this->addon('東京地下鉄1000系セット改');
        $this->addon('東京の地下鉄車両');
        $second = $this->addon('東京地下鉄2000系セット', postType: ArticlePostType::AddonIntroduction);

        $similar = $this->similarAddons($source);

        $this->assertSame([$first->id, $second->id, $third->id], array_column($similar, 'id'));
        $first->load('user');
        $this->assertSame([
            'id' => $first->id,
            'title' => '東京地下鉄1000系セット改',
            'url' => parse_url($first->showUrl(), PHP_URL_PATH),
            'user' => ['name' => $first->user->name],
        ], $similar[0]);
    }

    public function test_タイトルの近さが下限ちょうどなら出し下回れば出さない(): void
    {
        $source = $this->addon(self::TITLE);
        $atThreshold = $this->addon('東京の地下鉄車両'); // 0.2
        $this->addon('地下鉄の駅舎'); // 0.14
        $this->addon('国鉄キハ40形'); // 0

        $this->assertSame([$atThreshold->id], array_column($this->similarAddons($source), 'id'));
    }

    public function test_近い候補が無ければ空にする(): void
    {
        $source = $this->addon(self::TITLE);
        $this->addon('地下鉄の駅舎');

        $this->assertSame([], $this->similarAddons($source));
    }

    public function test_自分_同じ作者_手動の関連記事_公開中でない記事_削除された作者の記事を除く(): void
    {
        $source = $this->addon(self::TITLE);
        $control = $this->addon('東京地下鉄1000系セット改');

        $this->addon(self::TITLE, user: $source->user);

        $relatedTo = $this->addon(self::TITLE);
        $source->articles()->attach($relatedTo);
        $relatedFrom = $this->addon(self::TITLE);
        $relatedFrom->articles()->attach($source);

        foreach (ArticleStatus::cases() as $status) {
            if ($status !== ArticleStatus::Publish) {
                $this->addon(self::TITLE, status: $status);
            }
        }

        $this->addon(self::TITLE)->delete();

        $deletedUser = User::factory()->create();
        $this->addon(self::TITLE, user: $deletedUser);
        $deletedUser->delete();

        $this->assertSame([$control->id], array_column($this->similarAddons($source), 'id'));
    }

    public function test_種類とpakをそれぞれ共有しないアドオンとページ記事を除く(): void
    {
        $source = $this->addon(self::TITLE);
        $control = $this->addon('東京地下鉄1000系セット改');

        $this->addon(self::TITLE, addons: [$this->buildings]);
        $this->addon(self::TITLE, addons: []);
        $this->addon(self::TITLE, paks: [$this->pak64]);
        $this->addon(self::TITLE, paks: []);
        $this->addon(self::TITLE, postType: ArticlePostType::Page);
        $this->addon(self::TITLE, postType: ArticlePostType::Markdown);

        $this->assertSame([$control->id], array_column($this->similarAddons($source), 'id'));
    }

    public function test_pak問わずはどのpakとも一致する(): void
    {
        $anySource = $this->addon(self::TITLE, paks: [$this->pakAny]);
        $on64 = $this->addon('東京地下鉄1000系セット改', paks: [$this->pak64]);
        $this->addon('東京地下鉄1000系セット改', paks: []);

        $this->assertSame([$on64->id], array_column($this->similarAddons($anySource), 'id'), '元の記事が Pak問わず');

        $anySource->delete();
        $on128Source = $this->addon(self::TITLE, paks: [$this->pak128]);
        $anyCandidate = $this->addon('東京地下鉄2000系セット', paks: [$this->pakAny]);

        $this->assertSame([$anyCandidate->id], array_column($this->similarAddons($on128Source), 'id'), '候補が Pak問わず');
    }

    public function test_同点は共有するタグとpakの数_公開日の新しい順_i_dの大きい順に並べる(): void
    {
        $tag = Tag::factory()->create();
        $source = $this->addon(self::TITLE, paks: [$this->pak128, $this->pak64]);
        $source->tags()->attach($tag);

        $published = CarbonImmutable::parse('2026-01-01 00:00:00');
        // どれも同じタイトルなので、タイトルの近さは同点
        $olderTie = $this->addon('東京地下鉄セット', publishedAt: $published);
        $newer = $this->addon('東京地下鉄セット', publishedAt: $published->addDay());
        $newerTie = $this->addon('東京地下鉄セット', publishedAt: $published);
        $twoPaks = $this->addon('東京地下鉄セット', paks: [$this->pak128, $this->pak64], publishedAt: $published->subYear());
        $tagged = $this->addon('東京地下鉄セット', publishedAt: $published->subYear());
        $tagged->tags()->attach($tag);
        $this->assertGreaterThan($olderTie->id, $newerTie->id);

        $this->assertSame(
            [$tagged->id, $twoPaks->id, $newer->id],
            array_column($this->similarAddons($source), 'id'),
            '共有数（タグ 1 + pak 1 と pak 2 は同点）→ 公開日の順',
        );

        $tagged->delete();
        $twoPaks->delete();
        $newer->delete();

        $this->assertSame([$newerTie->id, $olderTie->id], array_column($this->similarAddons($source), 'id'), '公開日も同じなら ID の大きい順');
    }

    public function test_アドオン記事でないときと_種類かpakが無いときは空にする(): void
    {
        $this->addon('東京地下鉄1000系セット改');

        $this->assertSame([], $this->similarAddons($this->addon(self::TITLE, postType: ArticlePostType::Page)));
        $this->assertSame([], $this->similarAddons($this->addon(self::TITLE, addons: [])));
        $this->assertSame([], $this->similarAddons($this->addon(self::TITLE, paks: [])));
    }

    public function test_記事詳細の画面にも埋め込む(): void
    {
        $source = $this->addon(self::TITLE);
        $similar = $this->addon('東京地下鉄1000系セット改');

        $this->get(route('articles.show', ['userIdOrNickname' => $source->user_id, 'articleSlug' => $source->slug]))
            ->assertOk()
            ->assertSee('"similarAddons":[{"id":'.$similar->id.',', false);
    }

    public function test_計算が下限の時間を超えたら記事_i_dと候補の数をslowqueryのログに残す(): void
    {
        $source = $this->addon(self::TITLE);
        $this->addon('東京地下鉄1000系セット改');
        $this->addon('国鉄キハ40形');
        $finder = new SimilarAddonFinder(app(SimilarAddonRepository::class), slowLogMilliseconds: -1);

        Log::shouldReceive('channel')->once()->with('slowquery')->andReturnSelf();
        Log::shouldReceive('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'similar addons over -1ms'
            && $context['article_id'] === $source->id
            && $context['candidates'] === 2
            && is_float($context['time']));

        $this->assertCount(1, $finder->find($source));
    }

    public function test_計算が下限の時間以内ならログに残さない(): void
    {
        $source = $this->addon(self::TITLE);
        $this->addon('東京地下鉄1000系セット改');
        $finder = new SimilarAddonFinder(app(SimilarAddonRepository::class), slowLogMilliseconds: PHP_INT_MAX);

        Log::shouldReceive('channel')->never();

        $this->assertCount(1, $finder->find($source));
    }

    /**
     * @param  list<Category>|null  $paks  省略時は pak128
     * @param  list<Category>|null  $addons  省略時は鉄道車両
     */
    private function addon(
        string $title,
        ?User $user = null,
        ?array $paks = null,
        ?array $addons = null,
        ArticlePostType $postType = ArticlePostType::AddonPost,
        ArticleStatus $status = ArticleStatus::Publish,
        ?CarbonImmutable $publishedAt = null,
    ): Article {
        $factory = Article::factory();
        $factory = match ($postType) {
            ArticlePostType::AddonPost => $factory->addonPost(),
            ArticlePostType::AddonIntroduction => $factory->addonIntroduction(),
            ArticlePostType::Page => $factory->page(),
            ArticlePostType::Markdown => $factory->markdown(),
        };
        $article = $factory->create([
            'user_id' => ($user ?? User::factory()->create())->id,
            'title' => $title,
            'status' => $status,
            'published_at' => $publishedAt ?? CarbonImmutable::parse('2026-06-01 00:00:00'),
        ]);
        $categories = [...($paks ?? [$this->pak128]), ...($addons ?? [$this->trains])];
        $article->categories()->attach(array_map(fn (Category $category): int => $category->id, $categories));

        return $article;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function similarAddons(Article $article): array
    {
        $similar = $this->getJson(route('articles.show', [
            'userIdOrNickname' => $article->user_id,
            'articleSlug' => $article->slug,
        ]))->assertOk()->json('similarAddons');
        $this->assertIsArray($similar);
        $this->assertTrue(array_is_list($similar));

        /** @var list<array<string, mixed>> $similar */
        return $similar;
    }

    private function category(CategoryType $type, string $slug): Category
    {
        return Category::where('type', $type)->where('slug', $slug)->firstOrFail();
    }
}
