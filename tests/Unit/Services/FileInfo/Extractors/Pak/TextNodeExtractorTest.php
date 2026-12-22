<?php

declare(strict_types=1);

namespace Tests\Unit\Services\FileInfo\Extractors\Pak;

use App\Services\FileInfo\Extractors\Pak\Node;
use App\Services\FileInfo\Extractors\Pak\TextNodeExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\TestCase;

class TextNodeExtractorTest extends TestCase
{
    use MakesTestNodes;

    #[DataProvider('dataText')]
    public function test_文字コードによらず_utf8_で返す(string $text, string $encoding): void
    {
        $data = mb_convert_encoding($text, $encoding, 'UTF-8')."\0garbage";

        $this->assertSame($text, TextNodeExtractor::extract($this->makeNode(Node::OBJ_TEXT, $data)));
    }

    public static function dataText(): \Generator
    {
        yield '英数字' => ['JR_Kiha_40', 'UTF-8'];
        yield 'UTF-8 の日本語' => ['東京駅', 'UTF-8'];
        yield 'Shift-JIS の漢字' => ['鉄道', 'CP932'];
        yield 'Shift-JIS のかな' => ['キハ40形ディーゼルカー', 'CP932'];
        yield 'Shift-JIS の機種依存文字' => ['①髙島', 'CP932'];
        yield 'Shift-JIS の半角カナ' => ['ｷﾊ40', 'CP932'];
        yield 'ドイツ語' => ['Müller, Häuser Straße', 'Windows-1252'];
        yield '著作権記号' => ['© 2004 Prissi', 'Windows-1252'];
    }

    public function test_前後の空白は名前の一部として残す(): void
    {
        $this->assertSame(' a ', TextNodeExtractor::extract($this->makeNode(Node::OBJ_TEXT, " a \0")));
    }
}
