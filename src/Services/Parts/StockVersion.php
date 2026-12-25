<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;

/**
 * Canonical strong version tokens used to detect stale stock writes.
 */
final class StockVersion
{
    public static function forPart(Part $part): string
    {
        return $part->getStockVersionToken();
    }

    public static function forLot(PartLot $lot): string
    {
        if (!$lot->getPart() instanceof Part) {
            throw new \LogicException('Part lot has no associated part.');
        }

        return $lot->getStockVersionToken();
    }

    public static function normalizeHeaderToken(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $token = trim($value);
        if (str_starts_with($token, 'W/')) {
            $token = substr($token, 2);
        }
        if (strlen($token) >= 2 && $token[0] === '"' && str_ends_with($token, '"')) {
            $token = substr($token, 1, -1);
        }

        return $token === '' ? null : $token;
    }
}
