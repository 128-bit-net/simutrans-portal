<?php

declare(strict_types=1);

namespace Database\Seeders\Verification;

use App\Enums\ArticlePostType;
use App\Enums\ArticleStatus;
use App\Enums\CategoryType;
use App\Models\Article;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\Tag;
use App\Models\User;
use App\Services\FileInfo\FileInfoService;
use Carbon\CarbonImmutable;
use GdImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * 検証用の記事と、その添付ファイルの実体を作る
 */
class ArticleBuilder
{
    /** @var array<string, int>|null 「種別/スラッグ」 => カテゴリ ID */
    private ?array $categoryIds = null;

    public function __construct(private readonly FileInfoService $fileInfoService) {}

    /**
     * @param  array<string, mixed>  $contents
     * @param  list<string>  $categories  「種別/スラッグ」
     * @param  list<Attachment>  $attachments
     * @param  list<int>  $tagIds
     * @param  array<string, mixed>  $attributes
     */
    public function article(
        User $user,
        ArticlePostType $postType,
        string $title,
        array $contents,
        array $categories = [],
        array $attachments = [],
        array $tagIds = [],
        array $attributes = [],
    ): Article {
        $publishedAt = array_key_exists('published_at', $attributes) ? $attributes['published_at'] : CarbonImmutable::now()->subDays(30);

        $article = Article::factory()->create([
            'user_id' => $user->id,
            'post_type' => $postType,
            'title' => $title,
            'slug' => $title,
            'contents' => $contents,
            'status' => ArticleStatus::Publish,
            'published_at' => $publishedAt,
            'modified_at' => $publishedAt,
            'created_at' => $publishedAt ?? now(),
            ...$attributes,
        ]);

        $article->categories()->attach(array_map($this->categoryId(...), $categories));
        $article->tags()->attach($tagIds);
        $article->attachments()->saveMany($attachments);

        return $article;
    }

    /**
     * 車両と線路を描いた画像を添付にする
     *
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    public function image(User $user, string $name, int $width = 480, int $height = 360, int $hue = 0): Attachment
    {
        $image = imagecreatetruecolor($width, $height);
        $this->fill($image, 0, 0, $width, $height, [205, 228, 242]);
        $this->fill($image, 0, (int) ($height * 0.7), $width, $height, [126, 158, 98]);
        $this->fill($image, 0, (int) ($height * 0.74), $width, (int) ($height * 0.78), [92, 84, 78]);

        $body = [70 + ($hue * 53) % 180, 70 + ($hue * 97) % 180, 70 + ($hue * 31) % 180];
        $this->fill($image, (int) ($width * 0.1), (int) ($height * 0.42), (int) ($width * 0.9), (int) ($height * 0.72), $body);
        for ($window = 0; $window < 6; $window++) {
            $left = $width * (0.14 + $window * 0.125);
            $this->fill($image, (int) $left, (int) ($height * 0.48), (int) ($left + $width * 0.08), (int) ($height * 0.58), [38, 50, 64]);
        }

        ob_start();
        imagepng($image);

        return $this->file($user, $name, (string) ob_get_clean());
    }

    /**
     * @param  array<string, string>  $entries  ZIP 内のファイル名 => 内容
     */
    public function zip(User $user, string $name, array $entries, bool $parse = true): Attachment
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'verification');
        if ($temporaryPath === false) {
            throw new RuntimeException('一時ファイルを作れませんでした。');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($temporaryPath, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('ZIP を作れませんでした。');
            }
            foreach ($entries as $entryName => $content) {
                $zip->addFromString($entryName, $content);
            }
            $zip->close();
            $attachment = $this->file($user, $name, (string) file_get_contents($temporaryPath));
        } finally {
            unlink($temporaryPath);
        }

        if ($parse) {
            $this->fileInfoService->updateOrCreateFromZip($attachment);
        }

        return $attachment;
    }

    /**
     * @param  string|null  $content  null なら実体の無い添付にする
     * @param  int|null  $size  表示上のサイズ。null なら実体のサイズ
     */
    public function file(User $user, string $name, ?string $content, ?int $size = null): Attachment
    {
        $path = sprintf('user/%d/verification-%s.%s', $user->id, Str::uuid()->toString(), pathinfo($name, PATHINFO_EXTENSION));
        if ($content !== null) {
            Storage::disk('public')->put($path, $content);
        }

        return Attachment::factory()->create([
            'user_id' => $user->id,
            'original_name' => $name,
            'path' => $path,
            'size' => $size ?? strlen($content ?? ''),
        ]);
    }

    public function tag(string $name, ?User $user = null, ?string $description = null, bool $editable = true): int
    {
        return Tag::firstOrCreate(['name' => $name], [
            'description' => $description,
            'editable' => $editable,
            'created_by' => $user?->id,
            'last_modified_by' => $user?->id,
            'last_modified_at' => now(),
        ])->id;
    }

    /**
     * 閲覧数・ダウンロード数の日次・月次・年次・合計を、互いに矛盾しないように入れる
     *
     * @param  array<array-key, int>  $daily  Ymd => 件数
     * @param  int  $past  日次の記録より前の件数（合計にだけ足す）
     */
    public function counts(string $table, Article $article, array $daily, int $past = 0): void
    {
        $counts = [4 => ['total' => $past + array_sum($daily)]];
        foreach ($daily as $date => $count) {
            // Ymd の文字列キーは PHP が整数にする
            $date = (string) $date;
            $counts[1][$date] = $count;
            $counts[2][substr($date, 0, 6)] = ($counts[2][substr($date, 0, 6)] ?? 0) + $count;
            $counts[3][substr($date, 0, 4)] = ($counts[3][substr($date, 0, 4)] ?? 0) + $count;
        }

        $rows = [];
        foreach ($counts as $type => $periods) {
            foreach ($periods as $period => $count) {
                $rows[] = [
                    'user_id' => $article->user_id,
                    'article_id' => $article->id,
                    'type' => $type,
                    'period' => (string) $period,
                    'count' => $count,
                ];
            }
        }
        DB::table($table)->insert($rows);
    }

    /**
     * @return list<string> 「種別/スラッグ」
     */
    public function allAddonCategories(): array
    {
        return array_values(Category::whereIn('type', [CategoryType::Pak, CategoryType::Addon])->get()
            ->map(fn (Category $category): string => $category->type->value.'/'.strtolower($category->slug))
            ->all());
    }

    private function categoryId(string $key): int
    {
        $this->categoryIds ??= Category::all()->mapWithKeys(
            fn (Category $category): array => [$category->type->value.'/'.strtolower($category->slug) => $category->id]
        )->all();

        return $this->categoryIds[$key] ?? throw new RuntimeException('カテゴリがありません: '.$key);
    }

    /**
     * @param  array{int, int, int}  $rgb
     */
    private function fill(GdImage $image, int $left, int $top, int $right, int $bottom, array $rgb): void
    {
        imagefilledrectangle($image, $left, $top, $right, $bottom, (int) imagecolorallocate($image, ...$rgb));
    }
}
