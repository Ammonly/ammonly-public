<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Utils;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use Yiisoft\Json\Json;

/**
 * Shared JSON and Array Utility Helper.
 *
 * Provides optimized helper methods for decoding and sanitizing array data,
 * such as integer ID lists from JSON columns or HTTP input payloads.
 *
 * @package App\Shared\Utils
 */
final class JsonArrayHelper
{
    /**
     * Extracts and sanitizes an array of integer IDs from mixed input (array, JSON string, or CSV).
     *
     * @param mixed $value Raw input value.
     * @return array<int, int> Filtered list of integers.
     */
    public static function toIntList(mixed $value): array
    {
        if (is_array($value)) {
            return self::filterInts($value);
        }

        if (is_string($value) && $value !== '' && $value !== '[]') {
            $decoded = self::decode($value);
            $items = $decoded !== [] ? $decoded : explode(',', $value);
            return self::filterInts($items);
        }

        return [];
    }

    /**
     * Safely encodes a value to an unescaped UTF-8 JSON string.
     */
    public static function encode(mixed $value, string $fallback = '{}'): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : $fallback;
    }

    /**
     * Safely decodes a JSON string into an associative array with fallback.
     *
     * @param mixed $value JSON string or mixed value.
     * @param array<string, mixed> $default Fallback value if decoding fails.
     * @return array<string, mixed>
     */
    public static function decode(mixed $value, array $default = []): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value) || trim($value) === '') {
            return $default;
        }

        try {
            $decoded = Json::decode($value);
            $result = is_array($decoded) ? $decoded : $default;
        } catch (Exception) {
            $result = $default;
        }

        return $result;
    }

    /**
     * Filters and converts array items to integers.
     *
     * @param array<mixed> $items Raw items array.
     * @return array<int, int> List of integers.
     */
    private static function filterInts(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            $trimmed = is_string($item) ? trim($item) : $item;
            if (is_numeric($trimmed)) {
                $result[] = (int) $trimmed;
            }
        }

        return array_values(array_unique($result));
    }
}
