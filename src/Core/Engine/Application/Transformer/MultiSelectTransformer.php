<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Multi-Selection Picklist UiType Transformer (UiType 6015: multi_select).
 *
 * Read: resolves stored JSON array of picklist keys into human-readable labels from filter_options.
 * Write: normalizes array/JSON/CSV input, enforces filter_options allowlist when populated, and
 * serializes into a deduplicated JSON array string (defaulting to '[]').
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class MultiSelectTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, ['multi_select', '6015'], true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        $keys = self::parseKeys($rawValue);
        if ($keys === []) {
            return '';
        }

        $labels = [];
        foreach ($keys as $key) {
            $labels[] = (string) ($field->filterOptions[$key] ?? $key);
        }

        return implode(', ', $labels);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): string
    {
        $keys = self::parseKeys($inputValue);
        if ($field->filterOptions !== []) {
            $keys = array_values(array_filter(
                $keys,
                static fn(string $key): bool => array_key_exists($key, $field->filterOptions)
            ));
        }

        $encoded = json_encode($keys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : '[]';
    }

    /**
     * Parses mixed input (array, JSON array string, or comma-delimited string) into unique non-empty keys.
     *
     * @param mixed $input Raw value from DB or HTTP payload.
     * @return list<string> Deduplicated picklist option keys.
     */
    public static function parseKeys(mixed $input): array
    {
        $rawItems = self::extractRawItems($input);
        $unique = [];
        foreach ($rawItems as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $clean = trim((string) $item);
            if ($clean !== '' && !in_array($clean, $unique, true)) {
                $unique[] = $clean;
            }
        }

        return $unique;
    }

    /** @return array<mixed> */
    private static function extractRawItems(mixed $input): array
    {
        if (is_array($input)) {
            return $input;
        }

        $trimmed = is_scalar($input) ? trim((string) $input) : '';
        if ($trimmed === '' || $trimmed === '[]') {
            return [];
        }

        return self::decodeStringItems($trimmed);
    }

    /** @return array<mixed> */
    private static function decodeStringItems(string $trimmed): array
    {
        if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
            $decoded = json_decode($trimmed, true);

            return is_array($decoded) ? $decoded : [];
        }

        return explode(',', $trimmed);
    }
}
