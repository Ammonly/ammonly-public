<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * TreeSelect UiType Transformer.
 *
 * Handles UiType: tree_select.
 * Normalizes, validates, and serializes hierarchical folder/category node path selections.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class TreeSelectTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, ['tree_select', 'tree_categories', 'hierarchical_tree'], true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '[]';
        }

        $items = $this->parseItems($rawValue);
        if (empty($items)) {
            return '[]';
        }

        $encoded = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : '[]';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '' || $inputValue === '[]') {
            return null;
        }

        $items = $this->parseItems($inputValue);
        if (empty($items)) {
            return null;
        }

        $encoded = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : null;
    }

    /**
     * Parses raw input into a sanitized, unique array of string values.
     *
     * @param mixed $value Raw input value.
     * @return array<int, string> Sanitized list of category path keys.
     */
    private function parseItems(mixed $value): array
    {
        $rawArray = [];

        if (is_array($value)) {
            $rawArray = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || $trimmed === '[]') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $rawArray = $decoded;
            } else {
                $rawArray = [$trimmed];
            }
        }

        $clean = [];
        foreach ($rawArray as $item) {
            if (is_scalar($item)) {
                $strVal = trim((string) $item);
                if ($strVal !== '' && !in_array($strVal, $clean, true)) {
                    $clean[] = $strVal;
                }
            }
        }

        return $clean;
    }
}
