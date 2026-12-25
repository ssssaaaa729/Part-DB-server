<?php

declare(strict_types=1);

namespace App\ApiPlatform;

use Symfony\Component\HttpFoundation\Request;

final class StockPatchInspector
{
    /**
     * @param list<string> $fields
     */
    public static function containsAny(Request $request, array $fields): bool
    {
        try {
            $payload = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return self::scan($payload, $fields);
    }

    private static function scan(mixed $value, array $fields): bool
    {
        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $key => $child) {
            if (is_string($key) && in_array($key, $fields, true)) {
                return true;
            }
            if (self::scan($child, $fields)) {
                return true;
            }
        }

        return false;
    }
}
