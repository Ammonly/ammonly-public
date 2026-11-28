<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Color Picker UiType Transformer.
 *
 * Handles UiTypes: color_picker.
 * Normalizes, validates and trims color token strings (e.g. 'primary', 'success', 'danger').
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class ColorPickerTransformer extends AbstractStringTransformer
{
    /** @var string[] Supported UiType names. */
    private const array SUPPORTED = ['color_picker'];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }
}
