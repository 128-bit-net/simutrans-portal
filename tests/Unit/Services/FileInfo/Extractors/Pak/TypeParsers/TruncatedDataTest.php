<?php

declare(strict_types=1);

namespace Tests\Unit\Services\FileInfo\Extractors\Pak\TypeParsers;

use App\Exceptions\InvalidPakFileException;
use App\Services\FileInfo\Extractors\Pak\Node;
use App\Services\FileInfo\Extractors\Pak\PakMetadata;
use App\Services\FileInfo\Extractors\Pak\TypeParsers\BuildingParser;
use App\Services\FileInfo\Extractors\Pak\TypeParsers\FactoryParser;
use App\Services\FileInfo\Extractors\Pak\TypeParsers\GoodParser;
use App\Services\FileInfo\Extractors\Pak\TypeParsers\PedestrianParser;
use App\Services\FileInfo\Extractors\Pak\TypeParsers\TreeParser;
use App\Services\FileInfo\Extractors\Pak\TypeParsers\TypeParserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Unit\Services\FileInfo\Extractors\Pak\MakesTestNodes;
use Tests\Unit\TestCase;

class TruncatedDataTest extends TestCase
{
    use MakesTestNodes;

    #[DataProvider('dataParser')]
    public function test_途中で切れたデータは解析できない_pak_として扱う(TypeParserInterface $parser, string $type, string $data): void
    {
        $this->expectException(InvalidPakFileException::class);

        $parser->parse($this->makeNode($type, $data));
    }

    public static function dataParser(): \Generator
    {
        yield '建物' => [new BuildingParser, Node::OBJ_BUILDING, pack('v', 0x8005)];
        yield '工場' => [new FactoryParser, Node::OBJ_FACTORY, pack('v2', 0x8004, 1)];
        yield '歩行者' => [new PedestrianParser, Node::OBJ_PEDESTRIAN, pack('v2', 0x8002, 1)];
        yield '木' => [new TreeParser, Node::OBJ_TREE, pack('v', 0x8002)];
        yield '版を読めない空のデータ' => [new GoodParser, Node::OBJ_GOOD, ''];
    }

    public function test_種別ごとの情報を読めなくても名前と種別は残す(): void
    {
        $node = $this->makeNode(Node::OBJ_TREE, '', [
            $this->encodeNode(Node::OBJ_TEXT, "oak\0"),
            $this->encodeNode(Node::OBJ_TEXT, "author\0"),
        ]);

        $metadata = PakMetadata::fromNode($node, 1003);

        $this->assertSame('oak', $metadata->name);
        $this->assertSame('author', $metadata->copyright);
        $this->assertSame([], $metadata->typeSpecificData);
    }
}
