<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Single Select Dropdown UiType Transformer.
 *
 * Handles UiType: single_select.
 * Read: maps the stored key to a human-readable label from filter_options.
 * Write: validates that the input is one of the allowed values from filter_options when populated.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class SelectTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'single_select';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null) {
            return '';
        }

        $key = (string) $rawValue;

        return (string) ($field->filterOptions[$key] ?? $key);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        $key = ($inputValue === null || $inputValue === '') ? '' : trim((string) $inputValue);
        if ($key === '' || ($field->filterOptions !== [] && !array_key_exists($key, $field->filterOptions))) {
            return null;
        }

        return $key;
    }
}
