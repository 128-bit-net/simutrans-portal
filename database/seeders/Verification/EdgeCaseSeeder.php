<?php

declare(strict_types=1);

namespace Database\Seeders\Verification;

use App\Enums\ArticlePostType;
use App\Enums\ArticleStatus;
use App\Models\Article;
use App\Models\ArticleLinkCheckHistory;
use App\Models\Attachment;
use App\Models\MyList;
use App\Models\MyListItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * 境界値・欠落・公開状態など、表示が崩れやすい記事。タイトルの先頭に【検証】と確かめる内容を付ける
 */
class EdgeCaseSeeder extends Seeder
{
    private const array CATEGORIES = ['pak/128-japan', 'addon/trains'];

    private User $user;

    public function __construct(private readonly ArticleBuilder $builder) {}

    public function run(): void
    {
        $this->user = User::where('email', AccountSeeder::EDGE)->firstOrFail();

        $this->createTextCases();
        $this->createImageCases();
        $this->createFileCases();
        $this->createIntroductionCases();
        $this->createClassificationCases();
        $this->createPageCases();
        $hidden = $this->createStatusCases();
        $this->createDateAndCountCases();
        $this->createRelationCases($hidden);
        $this->createMyListCases($hidden);
    }

    private function createTextCases(): void
    {
        $this->addon('【検証】タイトル上限'.str_repeat('長', 245), ['slug' => 'edge-long-title']);
        $this->addon('【検証】改行できない英字'.str_repeat('W', 120), ['slug' => 'edge-unbreakable-title']);
        $this->addon('【検証】HTML <b>太字</b> & "引用" <script>alert(1)</script>', ['slug' => 'edge-html'], [
            'description' => '<script>alert(1)</script><b>太字にならない</b> & "引用" \'単引用\'',
            'author' => '<i>作者</i>',
        ]);
        $this->addon('【検証】絵文字🚃と異体字𠮷野家', ['slug' => 'edge-emoji-🚃'], ['description' => '👨‍👩‍👧‍👦 家族の絵文字と 𠮷 を含む説明']);
        $this->addon('【検証】説明が上限の 2048 文字', [], [
            'description' => str_repeat('説明文です。', 341).'終わ',
            'license' => str_repeat('条件です。', 400),
            'thanks' => str_repeat('謝辞です。', 400),
            'author' => str_repeat('作者名', 85),
        ]);
        $this->addon('【検証】説明に長い URL', [], ['description' => 'https://example.com/'.str_repeat('very-long-path/', 15)."\n".str_repeat('A', 300)]);
        $this->addon('【検証】任意項目がすべて空', [], ['author' => null, 'license' => null, 'thanks' => null, 'description' => '.'], []);
    }

    private function createImageCases(): void
    {
        $this->addon('【検証】サムネイル未設定', [], ['thumbnail' => null]);
        $missing = $this->builder->file($this->user, 'missing.png', null);
        $this->addon('【検証】サムネイルの実体が無い', [], ['thumbnail' => $missing->id], attachments: [$missing]);
        $this->addon('【検証】削除済みの画像を指すサムネイル', [], ['thumbnail' => 999999999]);
        foreach (['横長' => [1600, 80], '縦長' => [80, 1600], '極小' => [1, 1]] as $label => [$width, $height]) {
            $image = $this->builder->image($this->user, $label.'.png', $width, $height);
            $this->addon('【検証】サムネイルが'.$label, [], ['thumbnail' => $image->id], attachments: [$image]);
        }
    }

    private function createFileCases(): void
    {
        $this->addon('【検証】添付が未設定の投稿', [], ['file' => null]);
        $files = [
            '添付の実体が無い投稿' => $this->builder->file($this->user, 'missing.zip', null, 1024),
            '壊れた ZIP' => $this->builder->file($this->user, 'broken.zip', 'this is not a zip'),
            '空のファイル' => $this->builder->file($this->user, 'empty.zip', ''),
            'サイズ表示が 300MB' => $this->builder->file($this->user, 'huge.zip', 'dummy', 300 * 1024 * 1024),
            '長いファイル名' => $this->builder->zip($this->user, str_repeat('長いファイル名', 30).'.zip', ['readme.txt' => 'test']),
            'Shift_JIS の readme' => $this->builder->zip($this->user, 'sjis.zip', ['readme.txt' => mb_convert_encoding("日本語の説明です。\n架空の車両を収録しています。", 'SJIS-win', 'UTF-8')]),
            'ファイルが 200 個の ZIP' => $this->builder->zip($this->user, 'many.zip', $this->manyDats()),
        ];
        foreach ($files as $label => $file) {
            $this->addon('【検証】'.$label, [], ['file' => $file->id], attachments: [$file]);
        }

        // どの記事にも使っていない添付
        $this->builder->image($this->user, 'unused.png');
    }

    private function createIntroductionCases(): void
    {
        $dead = $this->introduction('【検証】リンク切れの紹介', ['link' => 'https://dead-link.invalid/addon.zip', 'link_type' => 'file']);
        ArticleLinkCheckHistory::factory()->create(['article_id' => $dead->id, 'failed_count' => 3, 'last_checked_at' => now()->subDay()]);

        $this->introduction('【検証】掲載許可なしの紹介', ['agreement' => false]);
        $this->introduction('【検証】ファイルへ直接リンクする紹介', ['link_type' => 'file', 'link' => 'https://example.com/addon.zip']);
        $this->introduction('【検証】リンクが上限の長さの紹介', ['link' => 'https://example.com/'.str_repeat('a', 235)]);
    }

    private function createClassificationCases(): void
    {
        $this->addon('【検証】カテゴリもタグも無い', categories: []);
        $this->addon('【検証】全 pak・全種類のカテゴリ', categories: $this->builder->allAddonCategories());

        $tagIds = [];
        for ($number = 1; $number <= 20; $number++) {
            $tagIds[] = $this->builder->tag(sprintf('検証タグ%02d', $number), $this->user);
        }
        $this->addon('【検証】タグ 20 個', tagIds: $tagIds);
        $longTag = $this->builder->tag('上限の二十文字まで使った検証用の長いタグ', $this->user, str_repeat('タグの説明。', 170));
        $lockedTag = $this->builder->tag('編集不可の検証タグ', $this->user, '編集できないタグです。', false);
        $this->addon('【検証】長いタグと編集不可のタグ', tagIds: [$longTag, $lockedTag]);
        $this->builder->tag('記事の無い検証タグ', $this->user);
    }

    private function createPageCases(): void
    {
        $image = $this->builder->image($this->user, 'section.png', 1200, 900);
        $this->builder->article($this->user, ArticlePostType::Page, '【検証】全種類のセクション', ['sections' => [
            ['type' => 'caption', 'caption' => '見出し'],
            ['type' => 'text', 'text' => "本文\n2 行目\n\nhttps://example.com/ を含む段落"],
            ['type' => 'url', 'url' => 'https://example.com/'.str_repeat('long/', 40)],
            ['type' => 'image', 'id' => $image->id],
            ['type' => 'image', 'id' => 999999999],
        ]], ['page/common'], [$image]);

        $this->builder->article($this->user, ArticlePostType::Markdown, '【検証】Markdown の全記法', ['markdown' => <<<'MD'
# 見出し 1
## 見出し 2
### 見出し 3

**太字** *斜体* ~~打ち消し~~ `code` [リンク](https://example.com/)

1. 番号付き
2. リスト
   - 入れ子

> 引用

```
const code = "とても長い行。とても長い行。とても長い行。とても長い行。とても長い行。とても長い行。とても長い行。";
```

| 列 1 | 列 2 | 列 3 | 列 4 | 列 5 | 列 6 |
|---|---|---|---|---|---|
| とても長いセルの内容 | とても長いセルの内容 | とても長いセルの内容 | とても長いセルの内容 | とても長いセルの内容 | とても長いセルの内容 |

![画像](/storage/default/image.png)

---

<script>alert(1)</script><img src="x" onerror="alert(1)">[危険なリンク](javascript:alert(1))
MD], ['page/others']);

        $this->builder->article($this->user, ArticlePostType::Markdown, '【検証】とても長い Markdown', [
            'markdown' => implode("\n\n", array_map(fn (int $number): string => "## 第 {$number} 節\n\n".str_repeat('長い本文です。', 60), range(1, 40))),
        ], ['page/common']);
    }

    /**
     * @return array<string, Article>
     */
    private function createStatusCases(): array
    {
        $now = CarbonImmutable::now();
        $articles = [
            'draft' => $this->addon('【検証】下書き', ['status' => ArticleStatus::Draft, 'published_at' => null, 'modified_at' => $now]),
            'private' => $this->addon('【検証】非公開', ['status' => ArticleStatus::Private]),
            'trash' => $this->addon('【検証】ゴミ箱', ['status' => ArticleStatus::Trash]),
            'reservation' => $this->addon('【検証】予約投稿', ['status' => ArticleStatus::Reservation, 'published_at' => $now->addDays(7), 'modified_at' => $now]),
            'deleted' => $this->addon('【検証】削除済み', ['deleted_at' => $now]),
        ];
        $this->addon('【検証】予約時刻を過ぎた予約投稿', ['status' => ArticleStatus::Reservation, 'published_at' => $now->subHour()]);

        $withdrawn = User::withTrashed()->where('email', AccountSeeder::WITHDRAWN)->firstOrFail();
        $articles['withdrawn'] = $this->builder->article($withdrawn, ArticlePostType::AddonIntroduction, '【検証】退会者の公開記事', [
            'description' => '退会者の記事', 'author' => '退会者', 'link' => 'https://example.com/', 'agreement' => true,
        ], self::CATEGORIES);

        return $articles;
    }

    private function createDateAndCountCases(): void
    {
        $now = CarbonImmutable::now();
        $this->addon('【検証】10 年前の公開で今日更新', ['published_at' => $now->subYears(10), 'modified_at' => $now->subMinutes(5)]);
        $this->addon('【検証】公開した直後', ['published_at' => $now->subMinute(), 'modified_at' => $now->subMinute()]);
        $this->addon('【検証】PR 記事', ['pr' => true]);

        $popular = $this->addon('【検証】閲覧数の桁が多い');
        $today = $now->format('Ymd');
        $this->builder->counts('view_counts', $popular, [$today => 123456], 9876543);
        $this->builder->counts('conversion_counts', $popular, [$today => 12345], 987654);
    }

    /**
     * @param  array<string, Article>  $hidden
     */
    private function createRelationCases(array $hidden): void
    {
        $many = $this->addon('【検証】関連記事が上限の 10 件');
        $ids = Article::where('status', ArticleStatus::Publish)->where('id', '<>', $many->id)->orderBy('id')->limit(9)->pluck('id')->all();
        $many->articles()->attach($ids);

        $broken = $this->addon('【検証】見られない記事だけを関連付け');
        $broken->articles()->attach(array_map(fn (Article $article): int => $article->id, array_values($hidden)));

        // 互いに関連付ける
        $many->articles()->attach($broken->id);
        $broken->articles()->attach($many->id);
    }

    /**
     * @param  array<string, Article>  $hidden
     */
    private function createMyListCases(array $hidden): void
    {
        $visibleIds = Article::where('status', ArticleStatus::Publish)->orderBy('id')->limit(45)->pluck('id')->all();
        $hiddenIds = array_map(fn (Article $article): int => $article->id, array_values($hidden));
        $lists = [
            ['title' => '【検証】空の公開リスト', 'note' => null, 'is_public' => true, 'slug' => 'edge-empty-list', 'ids' => []],
            ['title' => '【検証】2 ページ以上の公開リスト', 'note' => str_repeat('長いメモ。', 100), 'is_public' => true, 'slug' => 'edge-long-list', 'ids' => $visibleIds],
            ['title' => '【検証】見られない記事を含む公開リスト', 'note' => null, 'is_public' => true, 'slug' => 'edge-hidden-list', 'ids' => [...$hiddenIds, $visibleIds[0]]],
            ['title' => '【検証】上限の長さ'.str_repeat('長', 111), 'note' => null, 'is_public' => false, 'slug' => 'edge-private-list', 'ids' => []],
        ];
        foreach ($lists as $list) {
            $ids = $list['ids'];
            unset($list['ids']);
            $myList = MyList::factory()->create(['user_id' => $this->user->id, ...$list]);
            foreach ($ids as $index => $id) {
                MyListItem::factory()->create([
                    'list_id' => $myList->id,
                    'article_id' => $id,
                    'note' => $index === 0 ? str_repeat('長', 255) : null,
                    'position' => $index + 1,
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $contents
     * @param  list<string>  $categories
     * @param  list<Attachment>  $attachments
     * @param  list<int>  $tagIds
     */
    private function addon(string $title, array $attributes = [], array $contents = [], array $categories = self::CATEGORIES, array $attachments = [], array $tagIds = []): Article
    {
        // 確かめる項目以外は正常な記事にする
        if (! array_key_exists('file', $contents)) {
            $file = $this->builder->zip($this->user, 'edge.zip', ['readme.txt' => '検証用']);
            $contents['file'] = $file->id;
            $attachments[] = $file;
        }
        if (! array_key_exists('thumbnail', $contents)) {
            $image = $this->builder->image($this->user, 'edge.png', hue: 5);
            $contents['thumbnail'] = $image->id;
            $attachments[] = $image;
        }

        return $this->builder->article($this->user, ArticlePostType::AddonPost, $title, [
            'description' => '検証用の記事です。',
            'author' => $this->user->name,
            'license' => null,
            'thanks' => null,
            ...$contents,
        ], $categories, $attachments, $tagIds, $attributes);
    }

    /**
     * @param  array<string, mixed>  $contents
     */
    private function introduction(string $title, array $contents): Article
    {
        $image = $this->builder->image($this->user, 'edge.png', hue: 8);

        return $this->builder->article($this->user, ArticlePostType::AddonIntroduction, $title, [
            'thumbnail' => $image->id,
            'description' => '検証用の紹介記事です。',
            'author' => '紹介先の作者',
            'link' => 'https://example.com/',
            'link_type' => null,
            'agreement' => true,
            'exclude_link_check' => false,
            ...$contents,
        ], self::CATEGORIES, [$image]);
    }

    /**
     * @return array<string, string>
     */
    private function manyDats(): array
    {
        $entries = [];
        for ($number = 1; $number <= 200; $number++) {
            $entries[sprintf('vehicles/car_%03d.dat', $number)] = sprintf("Obj=vehicle\nName=Many_%03d\nWaytype=track\n", $number);
        }

        return $entries;
    }
}
