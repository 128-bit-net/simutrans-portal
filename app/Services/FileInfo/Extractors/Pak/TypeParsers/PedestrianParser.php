<?php

declare(strict_types=1);

namespace App\Services\FileInfo\Extractors\Pak\TypeParsers;

use App\Exceptions\InvalidPakFileException;
use App\Services\FileInfo\Extractors\Pak\BinaryReader;
use App\Services\FileInfo\Extractors\Pak\Node;
use App\Services\FileInfo\Extractors\Pak\VersionStamp;

/**
 * Pedestrian（歩行者）パーサー
 *
 * - obj_pedestrian（歩行者）
 * - 街中を歩く歩行者の外観と動作を定義
 * - バージョン 0〜2 に対応
 *
 * バージョン履歴:
 * - v0: 旧形式。distribution_weight のみ（firstUint16 が weight として使用される）
 * - v1: steps_per_frame（歩行速度）、offset（描画オフセット）を追加
 * - v2: intro_date（導入日）、retire_date（廃止日）を追加
 *
 * @see simutrans/descriptor/reader/pedestrian_reader.cc
 */
class PedestrianParser implements TypeParserInterface
{
    private const int MAX_SUPPORTED_VERSION = 2;

    public function canParse(Node $node): bool
    {
        return $node->type === Node::OBJ_PEDESTRIAN;
    }

    /**
     * @return array{
     *     version: int,
     *     distribution_weight: int,
     *     steps_per_frame?: int,
     *     offset?: int,
     *     intro_date?: int,
     *     retire_date?: int
     * }
     */
    public function parse(Node $node): array
    {
        $stamp = VersionStamp::from($node->data);

        return match ($stamp->version) {
            0 => $this->parseVersion0($stamp->firstUint16),
            1 => $this->parseVersion1($node->data),
            2 => $this->parseVersion2($node->data),
            default => throw InvalidPakFileException::unsupportedTypeVersion('pedestrian', $stamp->version, self::MAX_SUPPORTED_VERSION),
        };
    }

    /**
     * Version 0: 旧形式。firstUint16 が distribution_weight
     *
     * @return array{version: int, distribution_weight: int}
     */
    private function parseVersion0(int $firstUint16): array
    {
        return [
            'version' => 0,
            'distribution_weight' => $firstUint16,
        ];
    }

    /**
     * Version 1: steps_per_frame、offset を追加
     *
     * @return array{
     *     version: int,
     *     distribution_weight: int,
     *     steps_per_frame: int,
     *     offset: int
     * }
     */
    private function parseVersion1(string $data): array
    {
        $reader = new BinaryReader($data);
        $reader->skip(2); // version

        return [
            'version' => 1,
            'distribution_weight' => $reader->readUint16LE(),
            'steps_per_frame' => $reader->readUint16LE(),
            'offset' => $reader->readUint16LE(),
        ];
    }

    /**
     * Version 2: intro_date、retire_date を追加
     *
     * @return array{
     *     version: int,
     *     distribution_weight: int,
     *     steps_per_frame: int,
     *     offset: int,
     *     intro_date: int,
     *     retire_date: int
     * }
     */
    private function parseVersion2(string $data): array
    {
        $reader = new BinaryReader($data);
        $reader->skip(2); // version

        return [
            'version' => 2,
            'distribution_weight' => $reader->readUint16LE(),
            'steps_per_frame' => $reader->readUint16LE(),
            'offset' => $reader->readUint16LE(),
            'intro_date' => $reader->readUint16LE(),
            'retire_date' => $reader->readUint16LE(),
        ];
    }
}
