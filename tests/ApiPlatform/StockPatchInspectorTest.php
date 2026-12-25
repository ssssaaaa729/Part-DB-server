<?php

declare(strict_types=1);

namespace App\Tests\ApiPlatform;

use App\ApiPlatform\StockPatchInspector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class StockPatchInspectorTest extends TestCase
{
    public function testFindsStockFieldsInJsonApiAndNestedPayloads(): void
    {
        $jsonApi = new Request(content: json_encode([
            'data' => [
                'type' => 'Part',
                'id' => '1',
                'relationships' => [
                    'partLots' => ['data' => []],
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        self::assertTrue(StockPatchInspector::containsAny($jsonApi, ['partLots', 'part_lots', 'partUnit', 'part_unit']));

        $jsonLd = new Request(content: json_encode([
            '@id' => '/api/parts/1',
            'partUnit' => '/api/measurement_units/1',
        ], JSON_THROW_ON_ERROR));
        self::assertTrue(StockPatchInspector::containsAny($jsonLd, ['partLots', 'part_lots', 'partUnit', 'part_unit']));
    }

    public function testIgnoresMetadataOnlyAndMalformedPayloads(): void
    {
        $metadata = new Request(content: json_encode(['name' => 'Renamed'], JSON_THROW_ON_ERROR));
        self::assertFalse(StockPatchInspector::containsAny($metadata, ['partLots', 'part_lots', 'partUnit', 'part_unit']));
        self::assertFalse(StockPatchInspector::containsAny(new Request(content: 'not-json'), ['amount']));
    }
}
