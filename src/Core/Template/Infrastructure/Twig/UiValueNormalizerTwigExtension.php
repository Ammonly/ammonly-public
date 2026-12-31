<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use BackedEnum;
use Stringable;
use Twig\Attribute\AsTwigFilter;
use Twig\Extension\AttributeExtension;
use UnitEnum;

/**
 * Deterministic scalar, JSON-text, and ID-list value normalizers for Twig UIType & Engine templates.
 *
 * Eliminates runtime `Array to string conversion` crashes when record columns contain decoded JSON arrays,
 * co-owner maps, or PHP 8.6 enums while keeping zero memory overhead on non-template requests.
 *
 * @package App\Core\Template\Infrastructure\Twig
 */
final class UiValueNormalizerTwigExtension extends AttributeExtension
{
    #[AsTwigFilter('ui_scalar', alwaysAllowedInSandbox: true)]
    public static function toScalar(mixed $value, string $default = ''): string
    {
        return match (true) {
            $value === null => $default,
            is_string($value) => $value,
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_float($value) => (string) $value,
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Stringable => (string) $value,
            is_array($value) => self::normalizeArrayToScalar($value, $default),
            default => $default,
        };
    }

    #[AsTwigFilter('ui_json_text', alwaysAllowedInSandbox: true)]
    public static function toJsonText(mixed $value, string $default = ''): string
    {
        if (!is_array($value)) {
            return self::toScalar($value, $default);
        }

        return $value === [] ? $default : self::encodeJsonOrDefault($value, $default);
    }

    /**
     * @return list<string>
     */
    #[AsTwigFilter('ui_id_list', alwaysAllowedInSandbox: true)]
    public static function toIdList(mixed $value): array
    {
        if ($value === null || $value === '' || $value === [] || is_bool($value)) {
            return [];
        }
        if (is_string($value)) {
            return self::parseStringIdList($value);
        }

        return is_iterable($value) ? self::flattenIterableIds($value) : self::singleScalarIdList($value);
    }

    /**
     * @return list<string>
     */
    private static function singleScalarIdList(mixed $value): array
    {
        $scalar = trim(self::toScalar($value));

        return $scalar !== '' ? [$scalar] : [];
    }

    /**
     * @param array<mixed, mixed> $items
     */
    private static function encodeJsonOrDefault(array $items, string $default): string
    {
        $encoded = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : $default;
    }

    /**
     * @param array<mixed, mixed> $items
     */
    private static function normalizeArrayToScalar(array $items, string $default): string
    {
        if ($items === [] || !array_is_list($items) || self::containsNestedArray($items)) {
            return $items === [] ? $default : self::encodeJsonOrDefault($items, $default);
        }
        $parts = [];
        foreach ($items as $item) {
            $str = $item === null ? '' : trim(self::toScalar($item));
            if ($str !== '') {
                $parts[] = $str;
            }
        }

        return $parts !== [] ? implode(', ', $parts) : $default;
    }

    /**
     * @param list<mixed> $items
     */
    private static function containsNestedArray(array $items): bool
    {
        foreach ($items as $item) {
            if (is_array($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function parseStringIdList(string $raw): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return [];
        }
        $decoded = (str_starts_with($trimmed, '[') || str_starts_with($trimmed, '{'))
            ? json_decode($trimmed, true)
            : null;
        if (is_array($decoded)) {
            return self::flattenIterableIds($decoded);
        }
        $result = [];
        foreach (explode(',', $trimmed) as $chunk) {
            $clean = trim($chunk);
            if ($clean !== '') {
                $result[$clean] = $clean;
            }
        }

        return array_values($result);
    }

    /**
     * @param iterable<mixed, mixed> $items
     * @return list<string>
     */
    private static function flattenIterableIds(iterable $items): array
    {
        $result = [];
        foreach ($items as $key => $entry) {
            foreach (self::extractEntryTokens($key, $entry) as $tok) {
                $result[$tok] = $tok;
            }
        }

        return array_values($result);
    }

    /**
     * @return list<string>
     */
    private static function extractEntryTokens(mixed $key, mixed $entry): array
    {
        if ($key === 'structures' && is_iterable($entry)) {
            return self::normalizeStructureTokens($entry);
        }
        if (is_iterable($entry)) {
            return self::flattenIterableIds($entry);
        }

        return self::singleScalarIdList($entry);
    }

    /**
     * @param iterable<mixed, mixed> $entries
     * @return list<string>
     */
    private static function normalizeStructureTokens(iterable $entries): array
    {
        $tokens = [];
        foreach ($entries as $sid) {
            $s = trim(self::toScalar($sid));
            if ($s !== '') {
                $tokens[] = str_starts_with($s, 'struct_') ? $s : 'struct_' . $s;
            }
        }

        return $tokens;
    }
}
