<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Fields Selector UiType Transformer.
 *
 * Handles UiType: fields_selector.
 * Strictly validates field keys via SqlIdentifierValidator::isValid() and serializes as compact JSON array.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class FieldsSelectorTransformer implements UiTypeTransformerInterface
{
    public const int MAX_FIELDS = 200;

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'fields_selector';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        return $this->normalizeToJsonArray($rawValue);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        return $this->normalizeToJsonArray($inputValue);
    }

    /**
     * Serializes an array or valid JSON string into a compact JSON array of validated field identifiers.
     *
     * @param mixed $value Raw input or database value.
     * @return string JSON-encoded array string.
     */
    private function normalizeToJsonArray(mixed $value): string
    {
        if ($value === null || $value === '' || $value === '[]') {
            return '[]';
        }

        $items = is_array($value) ? $value : json_decode((string) $value, true);
        if (!is_array($items)) {
            return '[]';
        }

        $valid = [];
        foreach ($items as $item) {
            if (count($valid) >= self::MAX_FIELDS) {
                break;
            }
            if (!is_string($item)) {
                continue;
            }
            $key = trim($item);
            if (SqlIdentifierValidator::isValid($key) && !in_array($key, $valid, true)) {
                $valid[] = $key;
            }
        }

        $encoded = json_encode($valid, JSON_UNESCAPED_UNICODE);

        return $encoded !== false ? $encoded : '[]';
    }
}
