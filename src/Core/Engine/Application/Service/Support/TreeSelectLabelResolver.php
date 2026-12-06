<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use PDO;

/**
 * Resolves human-readable category/node labels for `tree_select` (`6009`) fields
 * from `FieldMetadata::$filterOptions`.
 *
 * @package App\Core\Engine\Application\Service\Support
 */
final class TreeSelectLabelResolver implements ResettableCacheInterface
{
    public static function resetMemoryState(): void
    {
        // Stateless resolver retained under ResettableCacheInterface for registry compatibility.
    }

    /**
     * Batch-enriches `tree_select` fields on record rows with comma-joined human-readable labels.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $fields
     * @return list<array<string, mixed>>
     */
    public function batchEnrich(
        PDO $pdo,
        array $rows,
        array $fields,
        string $explicitPrefix = '',
        ?MetadataRepositoryInterface $metadata = null,
    ): array {
        foreach ($rows as &$row) {
            foreach ($fields as $field) {
                $raw = $row[$field->fieldKey] ?? null;
                $labels = self::resolveLabels($pdo, $field, $raw, $metadata, $explicitPrefix);
                if ($labels !== []) {
                    $row[$field->fieldKey] = implode(', ', $labels);
                }
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @return list<string>
     */
    public static function resolveLabels(
        ?PDO $pdo,
        FieldMetadata $field,
        mixed $rawValue,
        ?MetadataRepositoryInterface $metadata = null,
        string $explicitPrefix = '',
    ): array {
        unset($pdo, $metadata, $explicitPrefix);
        $codes = self::extractCodes($rawValue);
        if ($codes === []) {
            return [];
        }

        $optionLabels = [];
        self::collectOptionLabels($field->filterOptions, $optionLabels);

        $labels = [];
        foreach ($codes as $code) {
            $labels[] = $optionLabels[$code] ?? $code;
        }

        return $labels;
    }

    /**
     * @return list<string>
     */
    public static function extractCodes(mixed $value): array
    {
        $raw = [];
        if (is_array($value)) {
            $raw = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '' && $trimmed !== '[]') {
                $decoded = json_decode($trimmed, true);
                $raw = is_array($decoded) ? $decoded : [$trimmed];
            }
        }

        $codes = [];
        foreach ($raw as $item) {
            if (is_scalar($item)) {
                $str = trim((string) $item);
                if ($str !== '' && !in_array($str, $codes, true)) {
                    $codes[] = $str;
                }
            }
        }

        return $codes;
    }

    /**
     * @param array<int|string, mixed> $options
     * @param array<string, string>    &$out
     */
    private static function collectOptionLabels(array $options, array &$out): void
    {
        foreach ($options as $k => $entry) {
            if (is_string($k) && in_array($k, ['tree_template_id', 'allowed_modules', 'config'], true)) {
                continue;
            }
            if (is_scalar($entry) && is_string($k) && $k !== '') {
                $out[$k] = (string) $entry;
            } elseif (is_array($entry)) {
                self::collectArrayOptionNode($entry, $out);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $entry
     * @param array<string, string>    &$out
     */
    private static function collectArrayOptionNode(array $entry, array &$out): void
    {
        $code = $entry['value'] ?? $entry['id'] ?? $entry['code'] ?? null;
        $label = $entry['name'] ?? $entry['label'] ?? $entry['text'] ?? null;
        if (is_scalar($code) && trim((string) $code) !== '' && is_scalar($label)) {
            $out[trim((string) $code)] = (string) $label;
        }
        if (is_array($entry['children'] ?? null)) {
            self::collectOptionLabels($entry['children'], $out);
        }
    }
}
