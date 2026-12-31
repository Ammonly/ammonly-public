<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use App\Shared\Domain\Country\IsoCountryCatalog;

/**
 * ISO 3166-1 Country Picker UiType Transformer (`#6016` `country_picker`).
 *
 * Normalizes ISO-2 codes, ISO-3 codes, and multilingual country names into canonical
 * uppercase 2-letter ISO 3166-1 alpha-2 codes for storage and API/UI rendering.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class CountryPickerTransformer implements UiTypeTransformerInterface
{
    private const array SUPPORTED = ['country_picker', 'country', 'iso_country', '6016'];

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }

    /** {@inheritdoc} */
    public function transformRead(mixed $rawValue, FieldMetadata $field): string
    {
        if (!is_scalar($rawValue)) {
            return '';
        }
        $trimmed = trim((string) $rawValue);
        if ($trimmed === '') {
            return '';
        }

        $iso = IsoCountryCatalog::normalizeToCode($trimmed);

        return $iso !== '' ? $iso : $trimmed;
    }

    /** {@inheritdoc} */
    public function transformWrite(mixed $inputValue, FieldMetadata $field): ?string
    {
        if ($inputValue === null || !is_scalar($inputValue)) {
            return null;
        }

        $cleaned = GlobalInputSanitizer::sanitizeString((string) $inputValue, true, true, false);
        if ($cleaned === '') {
            return null;
        }

        $iso = IsoCountryCatalog::normalizeToCode($cleaned);

        return $iso !== '' ? $iso : $cleaned;
    }
}
