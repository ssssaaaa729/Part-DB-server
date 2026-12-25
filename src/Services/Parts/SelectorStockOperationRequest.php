<?php

declare(strict_types=1);

namespace App\Services\Parts;

use JsonException;

final readonly class SelectorStockOperationRequest
{
    public const MAX_SAFE_INTEGER = 9007199254740991;

    public function __construct(
        public string $operationId,
        public int $partId,
        public int $recordId,
        public string $direction,
        public int $quantity,
        public int $expectedPartId,
        public int $expectedRecordId,
        public string $expectedLocation,
        public string $expectedUnit,
        public string $expectedMode,
        public ?int $expectedAmount,
        public string $expectedVersion,
        public string $requestHash,
    ) {
    }

    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new \InvalidArgumentException('Request body must be valid JSON.');
        }

        if (!is_array($data)) {
            throw new \InvalidArgumentException('Request body must be a JSON object.');
        }

        self::assertExactKeys($data, ['operation_id', 'part_id', 'record_id', 'direction', 'quantity', 'expected']);
        $expected = $data['expected'] ?? null;
        if (!is_array($expected)) {
            throw new \InvalidArgumentException('expected must be a JSON object.');
        }
        self::assertExactKeys($expected, ['part_id', 'record_id', 'location', 'unit', 'mode', 'amount', 'version']);

        $operationId = self::string($data['operation_id'] ?? null, 'operation_id', 80);
        if (!preg_match('/^[A-Za-z0-9_-]{16,80}$/D', $operationId)) {
            throw new \InvalidArgumentException('operation_id has an invalid format.');
        }

        $partId = self::positiveInt($data['part_id'] ?? null, 'part_id');
        $recordId = self::positiveInt($data['record_id'] ?? null, 'record_id');
        $quantity = self::positiveInt($data['quantity'] ?? null, 'quantity');
        $direction = self::string($data['direction'] ?? null, 'direction', 8);
        if (!in_array($direction, ['take', 'return'], true)) {
            throw new \InvalidArgumentException('direction must be take or return.');
        }

        $expectedPartId = self::positiveInt($expected['part_id'] ?? null, 'expected.part_id');
        $expectedRecordId = self::positiveInt($expected['record_id'] ?? null, 'expected.record_id');
        $location = self::string($expected['location'] ?? null, 'expected.location', 4096, true);
        $unit = self::string($expected['unit'] ?? null, 'expected.unit', 16);
        if (!in_array($unit, ['piece', 'unsupported', 'unverified'], true)) {
            throw new \InvalidArgumentException('expected.unit is invalid.');
        }
        $mode = self::string($expected['mode'] ?? null, 'expected.mode', 16);
        if (!in_array($mode, ['counted', 'unknown', 'invalid'], true)) {
            throw new \InvalidArgumentException('expected.mode is invalid.');
        }

        $rawAmount = $expected['amount'] ?? null;
        if ($mode === 'counted') {
            $amount = self::nonNegativeInt($rawAmount, 'expected.amount');
        } elseif ($rawAmount !== null) {
            throw new \InvalidArgumentException('expected.amount must be null unless mode is counted.');
        } else {
            $amount = null;
        }

        $version = self::string($expected['version'] ?? null, 'expected.version', 80);
        if (!preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $version)) {
            throw new \InvalidArgumentException('expected.version has an invalid format.');
        }

        $canonical = [
            'operation_id' => $operationId,
            'part_id' => $partId,
            'record_id' => $recordId,
            'direction' => $direction,
            'quantity' => $quantity,
            'expected' => [
                'part_id' => $expectedPartId,
                'record_id' => $expectedRecordId,
                'location' => $location,
                'unit' => $unit,
                'mode' => $mode,
                'amount' => $amount,
                'version' => $version,
            ],
        ];
        $requestHash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));

        return new self(
            $operationId,
            $partId,
            $recordId,
            $direction,
            $quantity,
            $expectedPartId,
            $expectedRecordId,
            $location,
            $unit,
            $mode,
            $amount,
            $version,
            $requestHash,
        );
    }

    private static function assertExactKeys(array $data, array $required): void
    {
        $keys = array_keys($data);
        sort($keys);
        $expected = $required;
        sort($expected);
        if ($keys !== $expected) {
            throw new \InvalidArgumentException('Request contains missing or unexpected fields.');
        }
    }

    private static function positiveInt(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 1 || $value > self::MAX_SAFE_INTEGER) {
            throw new \InvalidArgumentException(sprintf('%s must be a positive safe integer.', $field));
        }

        return $value;
    }

    private static function nonNegativeInt(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 0 || $value > self::MAX_SAFE_INTEGER) {
            throw new \InvalidArgumentException(sprintf('%s must be a non-negative safe integer.', $field));
        }

        return $value;
    }

    private static function string(mixed $value, string $field, int $maxLength, bool $allowEmpty = false): string
    {
        if (!is_string($value) || strlen($value) > $maxLength || (!$allowEmpty && $value === '')) {
            throw new \InvalidArgumentException(sprintf('%s must be a valid string.', $field));
        }

        return $value;
    }
}
