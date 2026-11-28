<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Shared\Utils\JsonArrayHelper;

/**
 * Module Reference (Rel2Module) UiType Transformer.
 *
 * Handles UiType: module_reference (rel2module).
 * Read: displays pre-resolved module label or falls back to FK integer / multi-module IDs.
 * Write: casts valid module ID inputs to integer or JSON array.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class ModuleReferenceTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'module_reference' || $uitypeName === 'rel2module';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        if (is_string($rawValue) && str_starts_with($rawValue, '[')) {
            $ids = JsonArrayHelper::toIntList($rawValue);
            if ($ids !== []) {
                return implode(', ', $ids);
            }
        }

        return (string) $rawValue;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if (is_array($inputValue)) {
            $ids = array_values(array_filter(
                array_map('intval', $inputValue),
                static fn(int $id): bool => $id > 0
            ));
            return (string) json_encode($ids);
        }

        if (is_numeric($inputValue)) {
            return (int) $inputValue;
        }

        $relKey = $field->relationKey ?? '';
        $trimmed = ($relKey !== '' && $relKey !== 'id' && is_scalar($inputValue))
            ? trim((string) $inputValue)
            : '';

        return $trimmed !== '' ? $trimmed : null;
    }
}

