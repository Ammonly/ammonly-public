<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;

/**
 * Base Abstract String Transformer.
 *
 * Provides shared string sanitization and empty checking for string-based UiTypes.
 *
 * @package App\Core\Engine\Application\Transformer
 */
abstract class AbstractStringTransformer implements UiTypeTransformerInterface
{
    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if ($rawValue === null || $rawValue === '') {
            return '';
        }

        return trim((string) $rawValue);
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        if ($inputValue === null || $inputValue === '') {
            return null;
        }

        $cleaned = GlobalInputSanitizer::sanitizeString((string) $inputValue, true, true, false);

        return $cleaned !== '' ? $cleaned : null;
    }
}
