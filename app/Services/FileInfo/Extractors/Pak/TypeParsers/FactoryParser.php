<?php

declare(strict_types=1);

namespace App\Services\FileInfo\Extractors\Pak\TypeParsers;

use App\Enums\PakObjectType;
use App\Exceptions\InvalidPakFileException;
use App\Services\FileInfo\Extractors\Pak\BinaryReader;
use App\Services\FileInfo\Extractors\Pak\Node;
use App\Services\FileInfo\Extractors\Pak\ObjectTypeConverter;
use App\Services\FileInfo\Extractors\Pak\TextNodeExtractor;
use App\Services\FileInfo\Extractors\Pak\VersionStamp;
use Illuminate\Support\Facades\Log;

/**
 * Parser for factory (industrial building) nodes
 *
 * Factories produce and consume goods. They are the economic heart of Simutrans.
 * Supported versions: 0-6
 *
 * Child nodes: FSUP (supplier), FPRO (product), FFIE (field group, itself
 * containing FFCL field-class children), FSMO (smoke position).
 *
 * Note: the FFIE/FFCL/FSMO parsing (field-node nesting, version-stamp values)
 * is verified against the reader source below but not against a real
 * field-producing pak binary (e.g. an oil derrick) - none of this repo's
 * test fixtures contain field or smoke data. If a factory with known fields
 * shows an empty field list, re-check this against a real sample.
 *
 * @see https://github.com/aburch/simutrans/blob/master/src/simutrans/descriptor/reader/factory_reader.cc
 */
class FactoryParser implements TypeParserInterface
{
    private const int MAX_SUPPORTED_VERSION = 6;

    private const int MAX_SUPPORTED_FIELD_GROUP_VERSION = 3;

    private const int MAX_SUPPORTED_FIELD_CLASS_VERSION = 1;

    public function canParse(Node $node): bool
    {
        return $node->type === Node::OBJ_FACTORY;
    }

    /**
     * @return array<string, mixed>
     */
    public function parse(Node $node): array
    {
        $stamp = VersionStamp::from($node->data);
        $reader = new BinaryReader($node->data);
        $reader->skip(2);

        $result = match (true) {
            // Version 0 (legacy): firstUint16 is placement type
            ! $stamp->isVersioned => $this->parseVersion0($reader, $stamp->firstUint16),
            $stamp->version >= 1 && $stamp->version <= self::MAX_SUPPORTED_VERSION => $this->parseVersioned($reader, $stamp->version),
            default => throw InvalidPakFileException::unsupportedTypeVersion('factory', $stamp->version, self::MAX_SUPPORTED_VERSION),
        };

        // Extract input data from FSUP (factory supplier) child nodes
        $result['input'] = $this->extractInputFromChildren($node);

        // Extract output data from FPRO (factory product) child nodes
        $result['output'] = $this->extractOutputFromChildren($node);

        // Extract field group data from FFIE (factory field) child nodes.
        // Note: 'fields' (from parseCommonFields) is the raw field-slot count;
        // 'field_groups' holds the parsed FFIE/FFCL structures.
        //
        // FFIE/FFCL are versioned independently of the main FACT version, so an
        // unsupported field-group/class version is caught here rather than left
        // to propagate out of parse() - otherwise it would wipe out the whole
        // factory's data (productivity, price, input, output, ...) instead of
        // just the field section.
        try {
            $result['field_groups'] = $this->extractFieldsFromChildren($node);
        } catch (InvalidPakFileException $exception) {
            Log::warning('Skipping unsupported factory field group', [
                'exception' => $exception->getMessage(),
            ]);
            $result['field_groups'] = [];
        }

        // Extract smoke position data from FSMO (factory smoke) child nodes
        $result['smoke'] = $this->extractSmokeFromChildren($node);

        return $result;
    }

    /**
     * Parse version 0 (legacy - no version stamp)
     *
     * @return array<string, mixed>
     */
    private function parseVersion0(BinaryReader $reader, int $placement): array
    {
        $reader->skip(2); // always zero

        return [
            'version' => 0,
            'placement' => $placement,
            'productivity' => $reader->readUint16LE() | 0x8000,
            'range' => $reader->readUint16LE(),
            'distribution_weight' => $reader->readUint16LE(),
            'color' => $reader->readUint16LE() & 0xFF,
            'supplier_count' => $reader->readUint16LE(),
            'product_count' => $reader->readUint16LE(),
            'pax_level' => 12,
            'fields' => 0,
        ];
    }

    /**
     * Parse versions 1-6. Each version adds fields after those of the previous one.
     *
     * @return array<string, mixed>
     */
    private function parseVersioned(BinaryReader $reader, int $version): array
    {
        $result = [
            'version' => $version,
            'placement' => $reader->readUint16LE(),
            'productivity' => $reader->readUint16LE(),
            'range' => $reader->readUint16LE(),
            'distribution_weight' => $reader->readUint16LE(),
        ];

        // color is uint16 in v1, uint8 in v2+
        if ($version === 1) {
            $result['color'] = $reader->readUint16LE() & 0xFF;
        } else {
            $result['color'] = $reader->readUint8();
            $result['fields'] = $reader->readUint8();
        }

        $result['supplier_count'] = $reader->readUint16LE();
        $result['product_count'] = $reader->readUint16LE();
        $result['pax_level'] = $reader->readUint16LE();

        if ($version === 1) {
            $result['fields'] = 0;
        }

        // Some paks end before the expansion or boost/demand fields: keep what was read so far
        if ($version >= 2 && $reader->hasMore(8)) {
            // rescaled via rescale_probability() in source
            $result['expand_probability'] = $this->rescaleProbability($reader->readUint16LE());
            $result['expand_minimum'] = $reader->readUint16LE();
            $result['expand_range'] = $reader->readUint16LE();
            $result['expand_times'] = $reader->readUint16LE();
        }

        if ($version >= 3 && $reader->hasMore(12)) {
            $result['electric_boost'] = $reader->readUint16LE();
            $result['pax_boost'] = $reader->readUint16LE();
            $result['mail_boost'] = $reader->readUint16LE();
            $result['electric_demand'] = $reader->readUint16LE();
            $result['pax_demand'] = $reader->readUint16LE();
            $result['mail_demand'] = $reader->readUint16LE();
        }

        if ($version >= 6) {
            $result['electricity_producer'] = $reader->readUint8();
        }

        if ($version >= 4) {
            $result['sound_interval'] = $reader->readUint32LE();
            $result['sound_id'] = $reader->readSint8();
        }

        if ($version >= 5) {
            $result['smokerotations'] = $reader->readSint8();
            $reader->skip(32); // smoke tile and offset data (4 tiles * 8 bytes each)
            $result['smokeuplift'] = $reader->readUint16LE();
            $result['smokelifetime'] = $reader->readUint16LE();
        }

        return $result;
    }

    /**
     * Combine 256 independent rounds of a p/10000 chance into a single probability.
     *
     * The 10000 (万分率) scale here is ported bit-for-bit from upstream's
     * fixed-point algorithm and intentionally left as a literal rather than
     * a named constant. The same value is mirrored (for display purposes
     * only) as PAK_UNIT_SCALES.PROBABILITY in
     * resources/js/features/articles/components/pak/pakConstants.ts.
     *
     * @see https://github.com/aburch/simutrans/blob/master/src/simutrans/descriptor/reader/factory_reader.cc rescale_probability()
     */
    private function rescaleProbability(int $p): int
    {
        if ($p === 0) {
            return 0;
        }

        if ($p >= 10000) {
            return 10000;
        }

        $pp = intdiv($p << 30, 10000);
        $qq = (1 << 30) - $pp;

        $ss = 256;
        while (($ss >>= 1) !== 0) {
            $pp += ($pp * $qq) >> 30;
            $qq = ($qq * $qq) >> 30;
        }

        return (($pp * 10000) + (1 << 29)) >> 30;
    }

    /**
     * Extract input data from FSUP (factory supplier) child nodes
     *
     * @return array<array{good: string, capacity: int, supplier: int, factor: int}>
     */
    private function extractInputFromChildren(Node $node): array
    {
        $inputs = [];

        foreach ($node->getChildren() as $child) {
            $childType = ObjectTypeConverter::toEnum($child->type);

            if ($childType !== PakObjectType::FactorySupplier) {
                continue;
            }

            $goodName = $this->extractGoodName($child);
            if ($goodName === null) {
                continue;
            }

            // Parse FSUP node data: capacity (uint16), supplier (uint16), factor (uint16)
            $reader = new BinaryReader($child->data);
            if ($reader->hasMore(6)) {
                $inputs[] = [
                    'good' => $goodName,
                    'capacity' => $reader->readUint16LE(),
                    'supplier' => $reader->readUint16LE(),
                    'factor' => $reader->readUint16LE(),
                ];
            }
        }

        return $inputs;
    }

    /**
     * Extract output data from FPRO (factory product) child nodes
     *
     * @return array<array{good: string, capacity: int, factor: int}>
     */
    private function extractOutputFromChildren(Node $node): array
    {
        $outputs = [];

        foreach ($node->getChildren() as $child) {
            $childType = ObjectTypeConverter::toEnum($child->type);

            if ($childType !== PakObjectType::FactoryProduct) {
                continue;
            }

            $goodName = $this->extractGoodName($child);
            if ($goodName === null) {
                continue;
            }

            // Parse FPRO node data: capacity (uint16), factor (uint16)
            $reader = new BinaryReader($child->data);
            if ($reader->hasMore(4)) {
                $outputs[] = [
                    'good' => $goodName,
                    'capacity' => $reader->readUint16LE(),
                    'factor' => $reader->readUint16LE(),
                ];
            }
        }

        return $outputs;
    }

    /**
     * Get the good name from the XREF child of a FSUP/FPRO node, without its "GOOD:" prefix
     */
    private function extractGoodName(Node $node): ?string
    {
        foreach ($node->getChildren() as $child) {
            if (ObjectTypeConverter::toEnum($child->type) === PakObjectType::Xref) {
                $name = TextNodeExtractor::extract($child);

                return strlen($name) > 5 ? substr($name, 5) : $name;
            }
        }

        return null;
    }

    /**
     * Extract field group data from FFIE (factory field) child nodes
     *
     * @return array<array{
     *     version: int,
     *     probability: int,
     *     max_fields: int,
     *     min_fields: int,
     *     start_fields: ?int,
     *     classes: array<array{snow_image: int, production_per_field: int, storage_capacity: int, spawn_weight: int}>
     * }>
     */
    private function extractFieldsFromChildren(Node $node): array
    {
        $groups = [];

        foreach ($node->getChildren() as $child) {
            if (ObjectTypeConverter::toEnum($child->type) === PakObjectType::FactoryFieldGroup) {
                $groups[] = $this->parseFieldGroup($child);
            }
        }

        return $groups;
    }

    /**
     * Parse a single FFIE (field group) node
     *
     * @return array{
     *     version: int,
     *     probability: int,
     *     max_fields: int,
     *     min_fields: int,
     *     start_fields: ?int,
     *     classes: array<array{snow_image: int, production_per_field: int, storage_capacity: int, spawn_weight: int}>
     * }
     */
    private function parseFieldGroup(Node $node): array
    {
        $reader = new BinaryReader($node->data);
        $version = $reader->readUint16LE() & 0x7FFF;

        if ($version === 1) {
            // v1: class data is embedded directly in the group node (single implicit class)
            $snowImage = $reader->readUint8();
            $probability = $this->rescaleProbability($reader->readUint16LE());
            $productionPerField = $reader->readUint16LE();

            return [
                'version' => 1,
                'probability' => $probability,
                'max_fields' => $reader->readUint16LE(),
                'min_fields' => $reader->readUint16LE(),
                'start_fields' => null,
                'classes' => [[
                    'snow_image' => $snowImage,
                    'production_per_field' => $productionPerField,
                    'storage_capacity' => 0,
                    'spawn_weight' => 1000,
                ]],
            ];
        }

        if ($version === 2 || $version === 3) {
            $probability = $this->rescaleProbability($reader->readUint16LE());
            $maxFields = $reader->readUint16LE();
            $minFields = $reader->readUint16LE();
            $startFields = $version === 3 ? $reader->readUint16LE() : null;
            $reader->readUint16LE(); // field_classes count (子ノードを直接数えるため未使用)

            return [
                'version' => $version,
                'probability' => $probability,
                'max_fields' => $maxFields,
                'min_fields' => $minFields,
                'start_fields' => $startFields,
                'classes' => $this->extractFieldClassesFromChildren($node),
            ];
        }

        throw InvalidPakFileException::unsupportedTypeVersion('ffield', $version, self::MAX_SUPPORTED_FIELD_GROUP_VERSION);
    }

    /**
     * Extract field class data from FFCL (field class) child nodes of a field group
     *
     * @return array<array{snow_image: int, production_per_field: int, storage_capacity: int, spawn_weight: int}>
     */
    private function extractFieldClassesFromChildren(Node $node): array
    {
        $classes = [];

        foreach ($node->getChildren() as $child) {
            if (ObjectTypeConverter::toEnum($child->type) === PakObjectType::FactoryFieldClass) {
                $classes[] = $this->parseFieldClass($child);
            }
        }

        return $classes;
    }

    /**
     * Parse a single FFCL (field class) node
     *
     * @return array{snow_image: int, production_per_field: int, storage_capacity: int, spawn_weight: int}
     */
    private function parseFieldClass(Node $node): array
    {
        $reader = new BinaryReader($node->data);
        $version = $reader->readUint16LE() & 0x7FFF;

        if ($version !== 1) {
            throw InvalidPakFileException::unsupportedTypeVersion('ffldclass', $version, self::MAX_SUPPORTED_FIELD_CLASS_VERSION);
        }

        return [
            'snow_image' => $reader->readUint8(),
            'production_per_field' => $reader->readUint16LE(),
            'storage_capacity' => $reader->readUint16LE(),
            'spawn_weight' => $reader->readUint16LE(),
        ];
    }

    /**
     * Extract smoke position data from FSMO (factory smoke) child nodes
     *
     * @return array<array{pos_x: int, pos_y: int, offset_x: int, offset_y: int}>
     */
    private function extractSmokeFromChildren(Node $node): array
    {
        $smoke = [];

        foreach ($node->getChildren() as $child) {
            if (ObjectTypeConverter::toEnum($child->type) === PakObjectType::FactorySmoke) {
                $smoke[] = $this->parseSmoke($child);
            }
        }

        return $smoke;
    }

    /**
     * Parse a single FSMO (smoke) node. Has no version stamp (factory_smoke_reader.cc).
     *
     * @return array{pos_x: int, pos_y: int, offset_x: int, offset_y: int}
     */
    private function parseSmoke(Node $node): array
    {
        $reader = new BinaryReader($node->data);

        return [
            'pos_x' => $reader->readSint16LE(),
            'pos_y' => $reader->readSint16LE(),
            'offset_x' => $reader->readSint16LE(),
            'offset_y' => $reader->readSint16LE(),
        ];
    }
}
