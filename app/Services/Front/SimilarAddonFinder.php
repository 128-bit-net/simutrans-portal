<?php

declare(strict_types=1);

namespace App\Services\Front;

use App\Enums\ArticlePostType;
use App\Enums\CategoryType;
use App\Models\Article;
use App\Models\Category;
use App\Repositories\Article\SimilarAddonRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * 記事詳細の「似ているアドオン」（ほかの作者の、種類と pak が同じでタイトルの近いアドオン記事）
 *
 * 調査（docs/records/2026-12-05_article-recommend-investigation.md）の (f) 案。AI は使わない。
 * 並び順は、タイトルの近さ → 共有するタグと pak の数 → 公開日の新しい順 → ID の大きい順。
 * 表示のたびに計算する（本番で 1 記事あたり中央値 11ms、最大 25ms）。
 * 計算が SLOW_LOG_MILLISECONDS を超えたら slowquery のログに残す。続くようなら、夜間に上位の候補をテーブルに保存する形に替える。
 */
class SimilarAddonFinder
{
    /** 出す件数の上限 */
    public const int LIMIT = 3;

    /**
     * タイトルの近さ（Jaccard 係数）の下限。これに届く候補が無い記事には枠を出さない。
     *
     * 調査の 30 記事の判定で、0.2 以上の候補は平均 1.53 点・0 点 1/34 件、0.15〜0.2 は平均 0.95 点だった。
     * 根拠は 30 記事だけなので暫定の値。クリックの計測を見て見直す。
     */
    public const float MIN_TITLE_SIMILARITY = 0.2;

    /**
     * 1 記事の計算（SQL と点数付けの合計）がこれを超えたらログに残す。
     * 個々の SQL は 100ms を超えると AppServiceProvider がログに残すが、この計算は複数の SQL と PHP の合計なので別に測る
     */
    public const int SLOW_LOG_MILLISECONDS = 50;

    public function __construct(
        private readonly SimilarAddonRepository $similarAddonRepository,
        private readonly int $slowLogMilliseconds = self::SLOW_LOG_MILLISECONDS,
    ) {}

    /**
     * @return Collection<int, Article>
     */
    public function find(Article $article): Collection
    {
        if (! in_array($article->post_type, [ArticlePostType::AddonPost, ArticlePostType::AddonIntroduction], true)) {
            return new Collection;
        }

        $startedAt = hrtime(true);
        $candidateCount = 0;
        $similarAddons = $this->rank($article, $candidateCount);

        $milliseconds = (hrtime(true) - $startedAt) / 1_000_000;
        if ($milliseconds > $this->slowLogMilliseconds) {
            Log::channel('slowquery')->info('similar addons over '.$this->slowLogMilliseconds.'ms', [
                'article_id' => $article->id,
                'candidates' => $candidateCount,
                'time' => round($milliseconds, 1),
            ]);
        }

        return $similarAddons;
    }

    /**
     * @param  int  $candidateCount  絞り込み後の候補の数（ログ用）
     * @return Collection<int, Article>
     */
    private function rank(Article $article, int &$candidateCount): Collection
    {

        $sourceBigrams = TitleSimilarity::bigrams($article->title);
        if ($sourceBigrams === []) {
            return new Collection;
        }

        $addons = $article->categories->filter(fn (Category $category): bool => $category->type === CategoryType::Addon);
        $paks = $article->categories->filter(fn (Category $category): bool => $category->type === CategoryType::Pak);

        $candidates = $this->similarAddonRepository->getCandidates(
            $article,
            array_values($addons->pluck('id')->all()),
            array_values($paks->pluck('id')->all()),
            $paks->contains(fn (Category $category): bool => $category->slug === 'any'),
        );
        $candidateCount = $candidates->count();

        /** @var array<int, float> $similarities */
        $similarities = [];
        foreach ($candidates as $candidate) {
            $similarity = TitleSimilarity::jaccard($sourceBigrams, TitleSimilarity::bigrams($candidate->title));
            if ($similarity >= self::MIN_TITLE_SIMILARITY) {
                $similarities[$candidate->id] = $similarity;
            }
        }

        $matched = $candidates->filter(fn (Article $candidate): bool => isset($similarities[$candidate->id]))->values();
        if ($matched->isEmpty()) {
            return new Collection;
        }

        $this->similarAddonRepository->loadTagsAndPaks($matched);
        $sourceTagIds = $article->tags->pluck('id')->all();
        $sourcePakIds = $paks->pluck('id')->all();
        $sharedCount = fn (Article $candidate): int => count(array_intersect($sourceTagIds, $candidate->tags->pluck('id')->all()))
            + count(array_intersect($sourcePakIds, $candidate->categories->pluck('id')->all()));

        $ranked = $matched
            ->sort(fn (Article $a, Article $b): int => [$similarities[$b->id], $sharedCount($b), $b->published_at?->getTimestamp() ?? 0, $b->id]
                <=> [$similarities[$a->id], $sharedCount($a), $a->published_at?->getTimestamp() ?? 0, $a->id])
            ->take(self::LIMIT)
            ->values();

        $this->similarAddonRepository->loadUsers($ranked);

        return $ranked;
    }
}
