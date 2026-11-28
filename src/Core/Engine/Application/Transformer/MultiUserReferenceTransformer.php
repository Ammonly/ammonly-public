<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Shared\Utils\JsonArrayHelper;

/**
 * Multi-User Reference UiType Transformer.
 *
 * Handles UiType: multi_user_reference.
 * Read: formats JSON-stored user IDs into comma-separated display values or badges.
 * Write: sanitizes and encodes user ID array into JSON for database storage.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class MultiUserReferenceTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'multi_user_reference';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        $ids = JsonArrayHelper::toIntList($rawValue);
        if ($ids !== []) {
            return implode(', ', $ids);
        }

        return is_string($rawValue) && $rawValue !== '' && $rawValue !== '[]'
            ? $rawValue
            : '';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?string
    {
        $rawList = $this->parseInputList($inputValue);
        if ($rawList === null) {
            return null;
        }

        $sanitized = [];
        foreach ($rawList as $item) {
            $parsed = $this->sanitizeReferenceItem(trim((string)$item));
            if ($parsed !== null) {
                $sanitized[] = $parsed;
            }
        }

        return $sanitized !== [] ? (string) json_encode(array_values(array_unique($sanitized))) : null;
    }

    /**
     * Parses input into list of raw reference items.
     *
     * @param mixed $inputValue Raw input value.
     * @return array<mixed>|null List of items or null if empty.
     */
    private function parseInputList(mixed $inputValue): ?array
    {
        if (is_array($inputValue)) {
            return $inputValue;
        }

        if (is_string($inputValue) && $inputValue !== '' && $inputValue !== '[]') {
            $decoded = json_decode($inputValue, true);
            return is_array($decoded) ? $decoded : explode(',', $inputValue);
        }

        return null;
    }

    /**
     * Sanitizes a single reference string (e.g. user ID or structure node prefix).
     *
     * @param string $itemStr Trimmed reference string.
     * @return string|int|null Sanitized reference token or null.
     */
    private function sanitizeReferenceItem(string $itemStr): string|int|null
    {
        if (str_starts_with($itemStr, 'struct_')) {
            $sid = (int)substr($itemStr, 7);
            return $sid > 0 ? 'struct_' . $sid : null;
        }

        if (is_numeric($itemStr) && (int)$itemStr > 0) {
            return (int)$itemStr;
        }

        return null;
    }
}
