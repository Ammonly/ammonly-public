<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Phone Input UiType Transformer.
 *
 * Handles UiType: phone_input (E.164 normalization, white-space cleaning, format validation).
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class PhoneInputTransformer extends AbstractStringTransformer
{
    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return $uitypeName === 'phone_input' || $uitypeName === 'phone' || $uitypeName === 'tel';
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): mixed
    {
        $raw = is_scalar($inputValue) ? trim((string)$inputValue) : '';
        if ($raw === '') {
            return null;
        }

        $hasPlus = str_starts_with($raw, '+') || str_starts_with($raw, '00');
        $cleanRaw = str_starts_with($raw, '00') ? substr($raw, 2) : $raw;
        $digitsOnly = preg_replace('/\D/', '', $cleanRaw) ?? '';

        if (strlen($digitsOnly) < 5) {
            return $raw;
        }

        return $hasPlus ? '+' . $digitsOnly : $digitsOnly;
    }
}
