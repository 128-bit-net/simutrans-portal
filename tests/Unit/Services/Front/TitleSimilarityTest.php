<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Front;

use App\Services\Front\TitleSimilarity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\TestCase;

/**
 * 期待値は調査の Python（compare.py の norm・bigrams、2026-12-05）で計算した値。
 * 公開中のアドオン記事 1,260 件のタイトルで、2-gram の集合が Python と一致することも確かめた
 */
class TitleSimilarityTest extends TestCase
{
    /**
     * @return array<string, array{string, string, float}>
     */
    public static function pairs(): array
    {
        return [
            '形式名の一部が同じ' => ['JR四国5000系マリンライナー(初期案)', 'JR四国　8600系', 0.25],
            '全角と半角は同じ文字として扱う' => ['ＪＲ西日本 ５２１系', 'JR西日本521系', 1.0],
            '大文字小文字と記号・空白・下線は無視する' => ['Port Set ver.4', 'port_set-VER4', 1.0],
            '下限ちょうど' => ['東京地下鉄1000系セット', '東京の地下鉄車両', 0.2],
            '共通の 2 文字が無い' => ['東京地下鉄1000系セット', '国鉄キハ40形', 0.0],
        ];
    }

    #[DataProvider('pairs')]
    public function test_文字2gramの_jaccard係数を返す(string $left, string $right, float $expected): void
    {
        $this->assertEqualsWithDelta(
            $expected,
            TitleSimilarity::jaccard(TitleSimilarity::bigrams($left), TitleSimilarity::bigrams($right)),
            1e-9,
        );
    }

    public function test_正規化して2文字に満たないタイトルはどれとも似ていない扱いにする(): void
    {
        $this->assertSame([], TitleSimilarity::bigrams('A'));
        $this->assertSame([], TitleSimilarity::bigrams('「・」'));
        $this->assertSame(0.0, TitleSimilarity::jaccard(TitleSimilarity::bigrams('A'), TitleSimilarity::bigrams('A')));
    }
}
