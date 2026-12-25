<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);


namespace App\Tests\API\Endpoints;

use App\Tests\API\Endpoints\CrudEndpointTestCase;

final class PartLotsEndpointTest extends CrudEndpointTestCase
{

    protected function getBasePath(): string
    {
        return '/api/part_lots';
    }

    public function testGetCollection(): void
    {
        $this->_testGetCollection();
        self::assertJsonContains([
            'hydra:totalItems' => 2,
        ]);
    }

    public function testGetItem(): void
    {
        $this->_testGetItem(1);
        $this->_testGetItem(2);
    }

    public function testFilterByUserBarcode(): void
    {
        $response = self::createAuthenticatedClient()->request('GET', '/api/part_lots?user_barcode=lot2_vendor_barcode');

        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'hydra:totalItems' => 1,
        ]);

        $json = $response->toArray();
        self::assertSame('/api/part_lots/2', $json['hydra:member'][0]['@id']);
    }

    public function testFilterByUserBarcodeUsingWildcard(): void
    {
        $response = self::createAuthenticatedClient()->request('GET', '/api/part_lots?user_barcode=lot2_%');

        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'hydra:totalItems' => 1,
        ]);

        $json = $response->toArray();
        self::assertSame('/api/part_lots/2', $json['hydra:member'][0]['@id']);
    }

    public function testCreateItem(): void
    {
        $this->_testPostItem([
            'name' => 'API test',
            'part' => '/api/parts/1',
            'storage_location' => '/api/storage_locations/1',
            'amount' => 100,
        ]);
    }

    public function testUpdateItem(): void
    {
        $client = self::createAuthenticatedClient();
        $lotResponse = $client->request('GET', '/api/part_lots/1');
        self::assertResponseIsSuccessful();
        $lot = $lotResponse->toArray();
        $partIri = is_array($lot['part'] ?? null) ? ($lot['part']['@id'] ?? null) : ($lot['part'] ?? null);
        self::assertIsString($partIri);

        $partResponse = $client->request('GET', $partIri);
        self::assertResponseIsSuccessful();
        $part = $partResponse->toArray();

        $version = sprintf(
            '"v1-%d-%d"',
            $part['stock_revision'],
            $lot['stock_revision'],
        );
        $response = $client->request('PATCH', '/api/part_lots/1', [
            'json' => ['amount' => 220],
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
                'If-Match' => $version,
            ],
        ]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/ld+json');
        self::assertJsonContains(['amount' => 220]);
    }

    public function testMetadataPatchDoesNotRequireStockVersion(): void
    {
        $client = self::createAuthenticatedClient();
        $response = $client->request('PATCH', '/api/part_lots/1', [
            'json' => ['description' => 'Metadata-only edit'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertJsonContains(['description' => 'Metadata-only edit', 'amount' => 1]);
    }

    public function testStockPatchCannotChangeOwningPart(): void
    {
        $client = self::createAuthenticatedClient();
        $lotResponse = $client->request('GET', '/api/part_lots/1');
        self::assertResponseIsSuccessful();
        $lot = $lotResponse->toArray();
        $partResponse = $client->request('GET', '/api/parts/3');
        self::assertResponseIsSuccessful();
        $part = $partResponse->toArray();
        $version = sprintf('"v1-%d-%d"', $part['stock_revision'], $lot['stock_revision']);

        $response = $client->request('PATCH', '/api/part_lots/1', [
            'json' => ['part' => '/api/parts/1'],
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
                'If-Match' => $version,
            ],
        ]);
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('owning part', (string) $response->getContent(false));
    }

    public function testPatchRequiresCurrentStockVersion(): void
    {
        $client = self::createAuthenticatedClient();
        $response = $client->request('PATCH', '/api/part_lots/1', [
            'json' => ['amount' => 220],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertResponseStatusCodeSame(428);

        $response = $client->request('PATCH', '/api/part_lots/1', [
            'json' => ['amount' => 220],
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
                'If-Match' => '"v1-0-0-0"',
            ],
        ]);
        self::assertResponseStatusCodeSame(412);
    }

    public function testDeleteItem(): void
    {
        $this->_testDeleteItem(1);
    }
}