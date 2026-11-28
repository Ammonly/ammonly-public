<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;

/**
 * Text Area UiType Transformer.
 *
 * Handles UiType: text_area.
 * Read: HTML-escapes multi-line text for safe grid display.
 * Write: strips HTML tags while preserving line breaks for DB storage.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class TextAreaTransformer extends AbstractStringTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'text_area';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $cleaned = GlobalInputSanitizer::sanitizeString((string) $inputValue, true, true, true);

        return $cleaned !== '' ? $cleaned : null;
    }
}
