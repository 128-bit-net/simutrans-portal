<?php

declare(strict_types=1);

namespace Database\Seeders\Verification;

use App\Actions\DataMask\MaskPersonalData;
use App\Enums\ArticlePostType;
use App\Models\Article;
use App\Models\MyList;
use App\Models\MyListItem;
use App\Models\Redirect;
use App\Models\User;
use App\Models\User\LoginHistory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * 一般的なユーザーと記事。投稿者・pak・種類の偏りは実際のサイトに寄せる（少数の投稿者と車両に集中する）
 *
 * 乱数の種を固定しているので、日付以外は毎回同じ内容になる。
 */
class GeneralArticleSeeder extends Seeder
{
    /** 投稿者ごとの記事数。先頭は検証用投稿者 */
    private const array ARTICLES_PER_USER = [48, 30, 20, 12, 8, 6, 5, 4, 3, 3, 2, 2, 1, 1, 1];

    private const array USER_NAMES = ['架空鉄道工房', 'みなと模型店', 'yamabiko', '北風車輛', 'Pixel Works', 'なのはな交通', 'つばめ製作所', 'Kaede', '海岸通り', '夕凪', 'Sample Railworks', 'もくれん', '三毛猫便', '旅する鉛筆'];

    /** スラッグ => 出やすさ */
    private const array PAKS = ['128-japan' => 55, '128' => 24, '64' => 16, '256-longscale' => 2, '192-comic' => 2, 'others' => 1];

    /** スラッグ => [出やすさ, 名詞の候補] */
    private const array ADDONS = [
        'trains' => [55, ['系通勤電車', '系急行電車', '形気動車', '形電気機関車', '系特急電車', '形貨車セット']],
        'rail-tools' => [10, ['号線路セット', '型信号機', '型架線柱']],
        'road-vehicles' => [8, ['型路線バス', '型トラック']],
        'road-tools' => [7, ['号道路セット', '型高架道路']],
        'buildings' => [7, ['号駅前ビル', '号住宅セット']],
        'seaport-tools' => [4, ['号港湾セット']],
        'ships' => [3, ['型貨物船', '型フェリー']],
        'aircrafts' => [3, ['型旅客機']],
        'tram-vehicle' => [3, ['形路面電車']],
    ];

    private const array REGIONS = ['みどり野', '青嶺', '潮見', '白樺', '若葉台', '七瀬', '桜坂', '月見', '風早', '霧島台'];

    private const array TAGS = ['通勤形', '急行形', '特急形', '気動車', '機関車', '貨車', '国鉄風', '私鉄風', '架空車両', '昭和', '平成', '令和', '高架', '地下', '複線', '駅舎', '都市', '田舎', '港', 'JR風', '低床', '連接', '寒冷地', '保存車両'];

    private const array LICENSES = ['cc-by-nc-sa', 'cc-by', 'cc0', 'cc-by-nc', 'cc-by-sa', 'mit-license', 'others'];

    private Randomizer $random;

    public function __construct(private readonly ArticleBuilder $builder)
    {
        $this->random = new Randomizer(new Mt19937(742));
    }

    public function run(): void
    {
        $author = User::where('email', AccountSeeder::AUTHOR)->firstOrFail();
        $tagIds = array_map(fn (string $name): int => $this->builder->tag($name, $author), self::TAGS);

        $articles = [];
        $number = 0;
        foreach ([$author, ...$this->createUsers()] as $index => $user) {
            $this->setProfile($user, $index);
            for ($count = 0; $count < self::ARTICLES_PER_USER[$index]; $count++) {
                $articles[] = $this->createArticle($user, $number++, $tagIds);
            }
        }

        $this->createAnnounces();
        $this->createCounts($articles);
        $this->relateArticles($articles);
        $this->createMyLists($author, $articles);
        $this->createAccountRecords($author);
    }

    /**
     * @return list<User>
     */
    private function createUsers(): array
    {
        $password = Hash::make(MaskPersonalData::PASSWORD);
        $users = [];
        foreach (self::USER_NAMES as $index => $name) {
            $users[] = User::factory()->create([
                'name' => $name,
                // 表示名を設定しているユーザーは少ない。無い場合は URL が ID になる
                'nickname' => $index % 5 === 0 ? 'sample-user-'.($index + 1) : null,
                'email' => sprintf('user%02d@example.com', $index + 1),
                'password' => $password,
                'invitation_code' => null,
            ]);
        }

        return $users;
    }

    private function setProfile(User $user, int $index): void
    {
        if ($index % 3 === 2) {
            return;
        }

        $avatar = $this->builder->image($user, 'avatar.png', 128, 128, $index);
        $profile = $user->profile()->firstOrFail();
        $profile->attachments()->save($avatar);
        $profile->update(['data' => [
            'avatar' => $avatar->id,
            'description' => "架空の鉄道を中心にアドオンを作っています。\n不具合があればお知らせください。",
            'website' => ['https://example.com/'.$user->id],
        ]]);
    }

    /**
     * @param  non-empty-list<int>  $tagIds
     */
    private function createArticle(User $user, int $number, array $tagIds): Article
    {
        $publishedAt = $this->publishedAt($number);
        // 10 件に 1 件は一般記事
        if ($number % 10 === 9) {
            return $this->createPage($user, $number, $publishedAt);
        }

        $pak = $this->pick(self::PAKS);
        $addon = $this->pick(array_map(fn (array $addon): int => $addon[0], self::ADDONS));
        $nouns = self::ADDONS[$addon][1];
        $name = $this->one(self::REGIONS).(1000 + $number * 10).$this->one($nouns);
        $image = $this->builder->image($user, 'screenshot.png', hue: $number);
        $license = $this->one(self::LICENSES);

        $contents = [
            'thumbnail' => $image->id,
            'description' => $this->description($name, $number),
            'author' => $user->name,
            'license' => $license === 'others' ? '再配布の際はご連絡ください。改造は自由です。' : null,
            'thanks' => $number % 4 === 0 ? 'テストに協力いただいた皆さん' : null,
        ];
        $categories = ['pak/'.$pak, 'addon/'.$addon, 'license/'.$license];
        // 一部は複数の pak に対応する
        if ($number % 12 === 0 && $pak !== '128') {
            $categories[] = 'pak/128';
        }
        if ($pak === '128') {
            $categories[] = 'pak128_position/'.($number % 3 === 0 ? 'new' : 'old');
        }

        $attachments = [$image];
        // 紹介記事と投稿記事は 3:7
        if ($number % 10 < 3) {
            $postType = ArticlePostType::AddonIntroduction;
            $contents += [
                'link' => 'https://example.com/addons/'.$number,
                'link_type' => $number % 2 === 0 ? 'page' : null,
                'agreement' => true,
                // 架空の URL なのでリンク切れの検査に含めない
                'exclude_link_check' => true,
            ];
        } else {
            $postType = ArticlePostType::AddonPost;
            $file = $this->builder->zip($user, sprintf('addon_%03d.zip', $number), $this->zipEntries($name, $number));
            $contents['file'] = $file->id;
            $attachments[] = $file;
        }

        return $this->builder->article(
            $user,
            $postType,
            $name,
            $contents,
            $categories,
            $attachments,
            $this->pickTags($tagIds, $number),
            [
                'published_at' => $publishedAt,
                'modified_at' => $this->modifiedAt($publishedAt, $number),
            ],
        );
    }

    private function createPage(User $user, int $number, CarbonImmutable $publishedAt): Article
    {
        $title = $this->one(self::REGIONS).'線の開発記録 その'.$number;
        $image = $this->builder->image($user, 'page.png', hue: $number);
        $isMarkdown = $number % 20 === 9;
        $contents = $isMarkdown
            ? ['thumbnail' => $image->id, 'markdown' => "## はじめに\n\n新しい路線を開業しました。\n\n- 全長 12km\n- 駅は 8 か所\n\n## 使ったアドオン\n\n[新着一覧](/latest)から探しました。"]
            : ['thumbnail' => $image->id, 'sections' => [
                ['type' => 'caption', 'caption' => '開業まで'],
                ['type' => 'text', 'text' => "川沿いに線路を敷き、駅を 8 か所に置きました。\n貨物の取り扱いはこれからです。"],
                ['type' => 'image', 'id' => $image->id],
            ]];

        return $this->builder->article(
            $user,
            $isMarkdown ? ArticlePostType::Markdown : ArticlePostType::Page,
            $title,
            $contents,
            ['page/common'],
            [$image],
            attributes: ['published_at' => $publishedAt, 'modified_at' => $publishedAt],
        );
    }

    private function createAnnounces(): void
    {
        $admin = User::where('email', AccountSeeder::ADMIN)->firstOrFail();
        foreach (['メンテナンスのお知らせ', '利用規約を改定しました', '検索機能を更新しました', '年末年始の対応について', 'サイトを公開しました'] as $index => $title) {
            $this->builder->article(
                $admin,
                ArticlePostType::Markdown,
                $title,
                ['markdown' => "# {$title}\n\n検証用のお知らせです。"],
                ['page/announce'],
                attributes: ['published_at' => CarbonImmutable::now()->subDays(3 + $index * 40)],
            );
        }
    }

    /**
     * @param  list<Article>  $articles
     */
    private function createCounts(array $articles): void
    {
        $today = CarbonImmutable::today();
        foreach ($articles as $index => $article) {
            // 一部の記事に人気が集中する
            $popularity = intdiv(40, $index % 23 + 1) + 1;
            $days = min(100, (int) $article->published_at?->diffInDays($today));
            $views = [];
            $conversions = [];
            for ($day = 0; $day <= $days; $day++) {
                $date = $today->subDays($day)->format('Ymd');
                $count = $this->random->getInt(0, $popularity);
                if ($count > 0) {
                    $views[$date] = $count;
                }
                if ($count >= 4) {
                    $conversions[$date] = intdiv($count, 4);
                }
            }
            $past = $days === 100 ? $popularity * 120 : 0;
            $this->builder->counts('view_counts', $article, $views, $past);
            $this->builder->counts('conversion_counts', $article, $conversions, intdiv($past, 5));
        }
    }

    /**
     * @param  list<Article>  $articles
     */
    private function relateArticles(array $articles): void
    {
        foreach ($articles as $index => $article) {
            if ($index % 7 === 0 && isset($articles[$index + 3])) {
                $article->articles()->attach([$articles[$index + 1]->id, $articles[$index + 3]->id]);
            }
        }
    }

    /**
     * @param  list<Article>  $articles
     */
    private function createMyLists(User $author, array $articles): void
    {
        $addons = array_values(array_filter($articles, fn (Article $article): bool => in_array($article->post_type, [ArticlePostType::AddonPost, ArticlePostType::AddonIntroduction], true)));

        $lists = [
            ['title' => '地方私鉄の環境を作る', 'note' => '新しくプレイ環境を作るときに入れるもの', 'is_public' => true, 'slug' => 'sample-public-list', 'count' => 12],
            ['title' => 'あとで試す', 'note' => null, 'is_public' => false, 'slug' => 'sample-private-list', 'count' => 5],
        ];
        foreach ($lists as $offset => $list) {
            $count = $list['count'];
            unset($list['count']);
            $myList = MyList::factory()->create(['user_id' => $author->id, ...$list]);
            foreach (array_slice($addons, $offset * 20, $count) as $position => $article) {
                MyListItem::factory()->create([
                    'list_id' => $myList->id,
                    'article_id' => $article->id,
                    'note' => $position % 3 === 0 ? '優先して入れる' : null,
                    'position' => $position + 1,
                ]);
            }
        }
    }

    private function createAccountRecords(User $author): void
    {
        $article = $author->articles()->orderBy('id')->firstOrFail();
        Redirect::factory()->create([
            'user_id' => $author->id,
            'from' => '/users/sample-author/old-slug',
            'to' => $article->showUrl(false),
        ]);
        LoginHistory::factory()->count(3)->create(['user_id' => $author->id]);
    }

    /**
     * 新着の確認ができるよう直近に寄せつつ、10 年前まで散らす
     */
    private function publishedAt(int $number): CarbonImmutable
    {
        $daysAgo = match (true) {
            $number % 5 === 0 => $this->random->getInt(0, 14),
            $number % 5 === 1 => $this->random->getInt(15, 180),
            default => $this->random->getInt(181, 3650),
        };

        return CarbonImmutable::now()->subDays($daysAgo)->subMinutes($this->random->getInt(1, 1000));
    }

    private function modifiedAt(CarbonImmutable $publishedAt, int $number): CarbonImmutable
    {
        if ($number % 4 !== 0) {
            return $publishedAt;
        }

        return $publishedAt->addSeconds($this->random->getInt(0, (int) $publishedAt->diffInSeconds(CarbonImmutable::now())));
    }

    private function description(string $name, int $number): string
    {
        $description = $name."です。\n架空の鉄道会社で使うことを想定して作りました。";
        if ($number % 2 === 0) {
            $description .= "\n\n【内容】\n・本体\n・色違い 2 種\n\n【使い方】\nZIP を展開し、中の pak ファイルを pak セットのフォルダに入れてください。";
        }
        if ($number % 5 === 0) {
            $description .= "\n\n動作確認: Simutrans 124.0\n詳しい説明: https://example.com/docs/".$number;
        }

        return $description;
    }

    /**
     * @return array<string, string>
     */
    private function zipEntries(string $name, int $number): array
    {
        $entries = [
            'readme.txt' => $name."\n\npak セットのフォルダに入れてください。\n改造・再配布は自由です。",
            sprintf('addon_%03d.dat', $number) => sprintf("Obj=vehicle\nName=Sample_%03d\nCopyright=sample\nWaytype=track\nSpeed=%d\n", $number, 80 + $number),
        ];
        // pak の解析結果の表示を確かめるため、一部にだけ本物の pak を入れる（1 つ約 1.3MB）
        if ($number % 25 === 3) {
            $entries['sample.pak'] = (string) file_get_contents(base_path('tests/Unit/Services/FileInfo/Extractors/file/test-60.pak'));
        }

        return $entries;
    }

    /**
     * 半分の記事にはタグが無い
     *
     * @param  non-empty-list<int>  $tagIds
     * @return list<int>
     */
    private function pickTags(array $tagIds, int $number): array
    {
        if ($number % 2 === 1) {
            return [];
        }

        return array_values(array_map(
            fn (int $key): int => $tagIds[$key],
            $this->random->pickArrayKeys($tagIds, $this->random->getInt(1, 6)),
        ));
    }

    /**
     * @param  non-empty-array<array-key, int>  $weights  値 => 出やすさ
     */
    private function pick(array $weights): string
    {
        $remaining = $this->random->getInt(1, array_sum($weights));
        foreach ($weights as $value => $weight) {
            $remaining -= $weight;
            if ($remaining <= 0) {
                break;
            }
        }

        return (string) $value;
    }

    /**
     * @param  non-empty-list<string>  $values
     */
    private function one(array $values): string
    {
        return $values[$this->random->getInt(0, count($values) - 1)];
    }
}
