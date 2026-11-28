<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Status Badge UiType Transformer.
 *
 * Handles UiType: badge_status.
 * Read: normalizes status value string for presentation layer formatting.
 * Write: returns the raw value unchanged (field is readonly in DB).
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class BadgeStatusTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'badge_status';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null) {
            return '';
        }

        $key = (string) $rawValue;
        if (isset($field->filterOptions[$key])) {
            return $field->filterOptions[$key];
        }

        if ($field->fieldKey === 'status' && ($key === '0' || $key === '1')) {
            $key = $key === '1' ? 'Success' : 'Failed';
        }

        return $key;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        return $inputValue;
    }
}
