<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * M:M Related Entities Read-Only Badges UiType Transformer (`7010` / `relation_mm_badges`).
 *
 * Formats batch-hydrated M:M relation arrays (`list<array{id: int|string, label: string}>`) into a display string
 * and returns `null` on write because M:M badge fields have no physical column on the source table.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class RelationMmBadgesTransformer implements UiTypeTransformerInterface
{
    private const array SUPPORTED_TYPES = [
        'relation_mm_badges',
        '7010',
    ];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED_TYPES, true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        unset($field);
        if (is_array($rawValue)) {
            return self::extractCommaLabels($rawValue);
        }
        if ($rawValue === null || $rawValue === '' || !is_scalar($rawValue)) {
            return '';
        }
        $trimmed = trim((string) $rawValue);
        $decoded = (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']'))
            ? json_decode($trimmed, true)
            : null;

        return is_array($decoded) ? self::extractCommaLabels($decoded) : $trimmed;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        unset($inputValue, $field);

        return null;
    }

    /**
     * @param array<int|string, mixed> $items
     */
    public static function extractCommaLabels(array $items): string
    {
        $labels = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $lbl = trim((string) ($item['label'] ?? ($item['name'] ?? '')));
                if ($lbl !== '') {
                    $labels[] = $lbl;
                }
            } elseif (is_scalar($item)) {
                $lbl = trim((string) $item);
                if ($lbl !== '') {
                    $labels[] = $lbl;
                }
            }
        }

        return implode(', ', $labels);
    }
}
