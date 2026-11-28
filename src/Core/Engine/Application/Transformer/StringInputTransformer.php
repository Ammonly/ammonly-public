<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * String Input UiType Transformer.
 *
 * Handles UiTypes: string_input.
 * Read: HTML-escapes and trims the value for safe grid display.
 * Write: trims whitespace and HTML-escapes for safe DB storage.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class StringInputTransformer extends AbstractStringTransformer
{
    /** @var string[] Supported UiType names. */
    private const array SUPPORTED = ['string_input'];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }
}
