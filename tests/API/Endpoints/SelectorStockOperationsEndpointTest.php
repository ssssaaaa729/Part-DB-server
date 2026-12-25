<?php

declare(strict_types=1);

namespace App\Tests\API\Endpoints;

use App\DataFixtures\APITokenFixtures;
use App\Tests\API\AuthenticatedApiTestCase;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class SelectorStockOperationsEndpointTest extends AuthenticatedApiTestCase
{
    private const OPERATION_ID = 'test-operation-0001';

    public function testReadTargetReturnsCanonicalStockState(): void
    {
        $response = self::createAuthenticatedClient()->request('GET', '/api/selector-stock-targets/1');
        self::assertResponseIsSuccessful();
        self::assertJsonContains([
            'part_id' => 3,
            'record_id' => 1,
            'location' => 'Node 1',
            'unit' => 'piece',
            'mode' => 'counted',
            'amount' => 1,
            'version' => 'v1-1-1',
        ]);
    }

    public function testTakeIsAtomicDurableAndIdempotent(): void
    {
        $client = self::createAuthenticatedClient();
        $target = $this->target($client, 1);
        $payload = $this->command($target, self::OPERATION_ID, 'take', 1);

        $first = $client->request('POST', '/api/selector-stock-operations', ['json' => $payload]);
        self::assertResponseIsSuccessful();
        $firstJson = $first->toArray();
        self::assertSame('succeeded', $firstJson['status']);
        self::assertSame('ok', $firstJson['code']);
        self::assertSame(1, $firstJson['before_amount']);
        self::assertSame(0, $firstJson['after_amount']);
        self::assertSame('Node 1', $firstJson['location']);
        self::assertNotEmpty($firstJson['evidence_reference']);

        $updated = $this->target($client, 1);
        self::assertSame(0, $updated['amount']);
        self::assertNotSame($target['version'], $updated['version']);

        $duplicate = $client->request('POST', '/api/selector-stock-operations', ['json' => $payload]);
        self::assertResponseIsSuccessful();
        self::assertSame($firstJson, $duplicate->toArray());
        self::assertSame(0, $this->target($client, 1)['amount']);

        $lookup = $client->request('GET', '/api/selector-stock-operations/'.self::OPERATION_ID);
        self::assertResponseIsSuccessful();
        self::assertSame($firstJson, $lookup->toArray());
    }

    public function testSameOperationWithDifferentCommandIsRejectedAsConflict(): void
    {
        $client = self::createAuthenticatedClient();
        $target = $this->target($client, 1);
        $payload = $this->command($target, self::OPERATION_ID, 'take', 1);
        $client->request('POST', '/api/selector-stock-operations', ['json' => $payload]);
        self::assertResponseIsSuccessful();

        $conflict = $client->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($target, self::OPERATION_ID, 'take', 2),
        ]);
        self::assertResponseStatusCodeSame(409);
        self::assertJsonContains(['error' => ['code' => 'operation_conflict']]);
    }

    public function testStaleExpectedStateIsRejectedAndPersisted(): void
    {
        $client = self::createAuthenticatedClient();
        $stale = $this->target($client, 1);
        $client->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($stale, 'test-operation-0002', 'take', 1),
        ]);
        self::assertResponseIsSuccessful();

        $second = $client->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($stale, 'test-operation-0003', 'return', 1),
        ]);
        self::assertResponseIsSuccessful();
        $receipt = $second->toArray();
        self::assertSame('rejected', $receipt['status']);
        self::assertSame('target_changed', $receipt['code']);
        self::assertNotEmpty($receipt['evidence_reference']);

        $lookup = $client->request('GET', '/api/selector-stock-operations/test-operation-0003');
        self::assertSame($receipt, $lookup->toArray());
    }

    public function testInsufficientStockAndUnknownModeAreRejectedWithoutMutation(): void
    {
        $client = self::createAuthenticatedClient();
        $target = $this->target($client, 1);
        $insufficient = $client->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($target, 'test-operation-0004', 'take', 2),
        ]);
        self::assertResponseIsSuccessful();
        $insufficientReceipt = $insufficient->toArray();
        self::assertSame('insufficient_stock', $insufficientReceipt['code']);
        self::assertSame(1, $insufficientReceipt['confirmed_amount']);
        self::assertNotEmpty($insufficientReceipt['target_observed_at']);
        self::assertSame(1, $this->target($client, 1)['amount']);

        $unknown = $client->request('PATCH', '/api/part_lots/1', [
            'json' => ['instock_unknown' => true],
            'headers' => [
                'Content-Type' => 'application/merge-patch+json',
                'If-Match' => '"'.$target['version'].'"',
            ],
        ]);
        self::assertResponseIsSuccessful();
        $current = $this->target($client, 1);
        self::assertSame('unknown', $current['mode']);

        $attempt = $client->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($current, 'test-operation-0005', 'return', 1),
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('unknown_stock', $attempt->toArray()['code']);
    }

    public function testReturnOverflowIsRejectedWithConfirmedSnapshot(): void
    {
        $client = self::createAuthenticatedClient();
        $current = $this->target($client, 1);
        self::assertSame(1, $current['amount']);

        $response = $client->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($current, 'test-operation-0010', 'return', 9007199254740991),
        ]);

        self::assertResponseIsSuccessful();
        $receipt = $response->toArray();
        self::assertSame('rejected', $receipt['status']);
        self::assertSame('quantity_overflow', $receipt['code']);
        self::assertSame(1, $receipt['confirmed_amount']);
        self::assertNotEmpty($receipt['target_observed_at']);
    }

    public function testOperationKeyIsCaseInsensitiveAcrossDatabases(): void
    {
        $client = self::createAuthenticatedClient();
        $target = $this->target($client, 1);
        $client->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($target, 'CaseSensitiveOp-01', 'take', 1),
        ]);
        self::assertResponseIsSuccessful();

        $conflict = $client->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($target, 'casesensitiveop-01', 'take', 1),
        ]);
        self::assertResponseStatusCodeSame(409);
        self::assertJsonContains(['error' => ['code' => 'operation_conflict']]);
    }

    public function testReadOnlyTokenGetsPersistentDeniedReceiptAndNoMutation(): void
    {
        $admin = self::createAuthenticatedClient();
        $target = $this->target($admin, 1);
        $readonly = static::createClient(defaultOptions: [
            'headers' => ['authorization' => 'Bearer '.APITokenFixtures::TOKEN_READONLY],
        ]);
        $response = $readonly->request('POST', '/api/selector-stock-operations', [
            'json' => $this->command($target, 'test-operation-0006', 'take', 1),
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame('rejected', $response->toArray()['status']);
        self::assertSame('upstream_denied', $response->toArray()['code']);
        self::assertSame(1, $this->target($admin, 1)['amount']);
    }

    public function testValidationAuthenticationAndMissingLookup(): void
    {
        $unauthenticated = static::createClient();
        $unauthenticated->request('GET', '/api/selector-stock-targets/1');
        self::assertResponseStatusCodeSame(401);

        $client = self::createAuthenticatedClient();
        $invalid = $client->request('POST', '/api/selector-stock-operations', ['json' => ['part_id' => true]]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['error' => ['code' => 'invalid_request']]);

        $missing = $client->request('GET', '/api/selector-stock-operations/unknown-operation-1234');
        self::assertResponseStatusCodeSame(404);
        self::assertJsonContains(['error' => ['code' => 'operation_not_found']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function target(object $client, int $recordId): array
    {
        $response = $client->request('GET', '/api/selector-stock-targets/'.$recordId);
        self::assertResponseIsSuccessful();

        return $response->toArray();
    }

    /**
     * @param array<string, mixed> $target
     * @return array<string, mixed>
     */
    private function command(array $target, string $operationId, string $direction, int $quantity): array
    {
        return [
            'operation_id' => $operationId,
            'part_id' => $target['part_id'],
            'record_id' => $target['record_id'],
            'direction' => $direction,
            'quantity' => $quantity,
            'expected' => $target,
        ];
    }
}
