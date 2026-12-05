<?php

declare(strict_types=1);

namespace App\Services\Front;

use Normalizer;

/**
 * 記事タイトルの近さ（文字 2-gram の Jaccard 係数）
 *
 * NFKC で正規化して小文字にし、記号と空白を除いてから 2 文字ずつに切る。
 * 調査（docs/records/2026-12-05_article-recommend-investigation.md）の (f) 案と同じ計算にする。
 */
final class TitleSimilarity
{
    /**
     * 正規化したタイトルの文字 2-gram。2 文字に満たないタイトルは空（どれとも似ていない扱い）
     *
     * @return array<string, true>
     */
    public static function bigrams(string $title): array
    {
        $characters = mb_str_split(self::normalize($title));
        $bigrams = [];
        for ($i = 0, $count = count($characters); $i < $count - 1; $i++) {
            $bigrams[$characters[$i].$characters[$i + 1]] = true;
        }

        return $bigrams;
    }

    /**
     * @param  array<string, true>  $left
     * @param  array<string, true>  $right
     */
    public static function jaccard(array $left, array $right): float
    {
        if ($left === [] || $right === []) {
            return 0.0;
        }

        return count(array_intersect_key($left, $right)) / count($left + $right);
    }

    private static function normalize(string $title): string
    {
        $normalized = Normalizer::normalize($title, Normalizer::FORM_KC);

        return (string) preg_replace('/[\W_]+/u', '', mb_strtolower($normalized === false ? $title : $normalized));
    }
}
