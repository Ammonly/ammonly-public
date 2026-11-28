<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Base Abstract Integer Reference Transformer.
 *
 * Provides shared read/write logic for foreign-key and entity reference UiTypes.
 *
 * @package App\Core\Engine\Application\Transformer
 */
abstract class AbstractIntegerReferenceTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        return (string) $rawValue;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }
        if (is_numeric($inputValue)) {
            return (int) $inputValue;
        }
        $relKey = $field->relationKey ?? '';

        return ($relKey !== '' && $relKey !== 'id' && is_scalar($inputValue))
            ? trim((string) $inputValue)
            : null;
    }
}
