<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Email Input UiType Transformer.
 *
 * Handles UiType: email_input with email validation and normalization.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class EmailInputTransformer extends AbstractStringTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'email_input' || $uitypeName === 'email';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        $email = is_scalar($inputValue) ? mb_strtolower(trim((string) $inputValue)) : '';
        if ($email === '') {
            return null;
        }

        $validated = filter_var($email, FILTER_VALIDATE_EMAIL);

        return $validated !== false ? (string) $validated : null;
    }
}
