<?php

declare(strict_types=1);

namespace App\Services\FileInfo\Extractors\Pak\TypeParsers;

use App\Enums\SimutransClimate;
use App\Exceptions\InvalidPakFileException;
use App\Services\FileInfo\Extractors\Pak\BinaryReader;
use App\Services\FileInfo\Extractors\Pak\BuildingTypeConverter;
use App\Services\FileInfo\Extractors\Pak\Node;
use App\Services\FileInfo\Extractors\Pak\VersionStamp;

/**
 * Building-specific parser for BUIL nodes
 */
class BuildingParser implements TypeParserInterface
{
    private const int MAX_SUPPORTED_VERSION = 11;

    public function canParse(Node $node): bool
    {
        return $node->type === Node::OBJ_BUILDING;
    }

    public function parse(Node $node): array
    {
        // Read version (may not be present in old versions)
        $version = VersionStamp::from($node->data)->version;
        $reader = new BinaryReader($node->data);
        $reader->skip(2);

        if ($version === 0) {
            // Version 0 format (old format)
            return $this->parseVersion0($reader);
        }

        if ($version > self::MAX_SUPPORTED_VERSION) {
            throw InvalidPakFileException::unsupportedTypeVersion('building', $version, self::MAX_SUPPORTED_VERSION);
        }

        // Version 1-11 format
        return $this->parseVersioned($reader, $version);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseVersion0(BinaryReader $reader): array
    {
        // The first uint16 is old_btyp (already skipped by parse()), skip another uint16
        $reader->skip(2);

        $type = $reader->readUint32LE();
        $level = $reader->readUint32LE();
        $extraData = $reader->readUint32LE();
        $sizeX = $reader->readUint16LE();
        $sizeY = $reader->readUint16LE();
        $layouts = $reader->readUint32LE();
        // v0 は climates/enables を保存しない (building_reader.cc: layouts の直後に flags を読む)
        $flags = $reader->readUint32LE();

        return $this->buildResult(
            version: 0,
            type: $type,
            level: $level,
            extraData: $extraData,
            sizeX: $sizeX,
            sizeY: $sizeY,
            layouts: $layouts,
            allowedClimates: 0x7F, // all_but_water_climate
            enables: 0x80,
            flags: $flags,
            distributionWeight: 100,
            introDate: 0,
            retireDate: 999912,
            animationTime: 300
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function parseVersioned(BinaryReader $reader, int $version): array
    {
        $reader->readUint8();
        $type = $reader->readUint8();
        $level = $reader->readUint16LE();
        $extraData = $reader->readUint32LE();
        $sizeX = $reader->readUint16LE();
        $sizeY = $reader->readUint16LE();
        $layouts = $reader->readUint8();

        // Allowed climates
        $allowedClimates = 0x7F; // Default: all_but_water_climate (all but water)
        if ($version >= 4) {
            $allowedClimates = $reader->readUint16LE() & 0xFF; // ALL_CLIMATES mask
        }

        // Enables
        if ($version >= 3) {
            $enables = $reader->readUint8();
        } elseif ($version >= 2) {
            $enables = 0x80;
        } else {
            $enables = 0x80;
        }

        // Flags
        $flags = $reader->readUint8();

        // Distribution weight
        $distributionWeight = $version >= 1 ? $reader->readUint8() : 100;

        // Intro/retire dates
        if ($version >= 3) {
            $introDate = $reader->readUint16LE();
            $retireDate = $reader->readUint16LE();
        } else {
            $introDate = 0;
            $retireDate = 999912;
        }

        // Animation time
        $animationTime = $version >= 5 ? $reader->readUint16LE() : 300;

        // Capacity, maintenance, price (version 8+); allow_underground (version 7+)
        $capacity = null;
        $maintenance = null;
        $price = null;
        $allowUnderground = null;

        if ($version >= 7) {
            if ($version >= 8) {
                $capacity = $reader->readUint16LE();

                if ($version >= 11) {
                    $maintenance = $reader->readSint64LE();
                    $price = $reader->readSint64LE();
                } else {
                    // version 8-10
                    $maintenance = $reader->readSint32LE();
                    $price = $reader->readSint32LE();
                }
            }

            $allowUnderground = $reader->readUint8();
        }

        // Preservation year/month (version 10+)
        $preservationYearMonth = null;
        if ($version >= 10) {
            $preservationYearMonth = $reader->readUint16LE();
        }

        return $this->buildResult(
            version: $version,
            type: $type,
            level: $level,
            extraData: $extraData,
            sizeX: $sizeX,
            sizeY: $sizeY,
            layouts: $layouts,
            allowedClimates: $allowedClimates,
            enables: $enables,
            flags: $flags,
            distributionWeight: $distributionWeight,
            introDate: $introDate,
            retireDate: $retireDate,
            animationTime: $animationTime,
            capacity: $capacity,
            maintenance: $maintenance,
            price: $price,
            allowUnderground: $allowUnderground,
            preservationYearMonth: $preservationYearMonth
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildResult(
        int $version,
        int $type,
        int $level,
        int $extraData,
        int $sizeX,
        int $sizeY,
        int $layouts,
        int $allowedClimates,
        int $enables,
        int $flags,
        int $distributionWeight,
        int $introDate,
        int $retireDate,
        int $animationTime,
        ?int $capacity = null,
        ?int $maintenance = null,
        ?int $price = null,
        ?int $allowUnderground = null,
        ?int $preservationYearMonth = null
    ): array {
        // Build allowed climates string
        $climateNames = SimutransClimate::fromBitFlags($allowedClimates);

        $result = [
            'version' => $version,
            'type' => $type,
            'level' => $level,
            'size_x' => $sizeX,
            'size_y' => $sizeY,
            'layouts' => $layouts,
            'allowed_climates' => $allowedClimates,
            'climate_names' => $climateNames,
            'enables' => $enables,
            'flags' => $flags,
            'distribution_weight' => $distributionWeight,
            'intro_date' => $introDate,
            'retire_date' => $retireDate,
            'animation_time' => $animationTime,
        ];

        // Add capacity, maintenance, price if available (version 8+)
        if ($capacity !== null) {
            $result['capacity'] = $capacity;
        }

        if ($maintenance !== null) {
            $result['maintenance'] = $maintenance;
        }

        if ($price !== null) {
            $result['price'] = $price;
        }

        if ($allowUnderground !== null) {
            $result['allow_underground'] = $allowUnderground;
        }

        if ($preservationYearMonth !== null) {
            $result['preservation_year_month'] = $preservationYearMonth;
        }

        // Add type-specific data
        if (BuildingTypeConverter::usesWaytype($type)) {
            // Transport buildings (depot, stop, extension, dock)
            $result['waytype'] = $extraData;
        } elseif (BuildingTypeConverter::isCityBuilding($type)) {
            // City buildings (residential, commercial, industrial)
            $result['cluster'] = $extraData;
        } elseif ($type === 1 || $type === 2) {
            // Attractions
            $result['min_population'] = $extraData;
        } elseif ($type === 7) {
            // Headquarters
            $result['hq_level'] = $extraData;
        }

        return $result;
    }
}
