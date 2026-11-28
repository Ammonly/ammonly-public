<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Boolean Switch UiType Transformer.
 *
 * Handles UiType: boolean_toggle.
 * Read: renders as an HTML badge (Active/Inactive) for grid display.
 * Write: normalizes truthy/falsy values to PHP int 1 or 0.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class BooleanTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'boolean_toggle';
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        return (bool) $rawValue ? '1' : '0';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null) {
            return 0;
        }

        return in_array($inputValue, [1, '1', 'true', 'on', true], true) ? 1 : 0;
    }
}
