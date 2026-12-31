<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Country\IsoCountryCatalog;
use App\Shared\Domain\Country\IsoCountryRegistryData;

/**
 * Pure domain normalizer mapping country names (EN/PL/DE/FR/ES/native) and ISO-3166-1 alpha-2/alpha-3 codes
 * into canonical `[isoCode, displayName]` pairs for storefront legal identity and fiscal exports.
 *
 * @package App\Core\Content\Settings\Domain\Model
 */
final readonly class IsoCountryNormalizer
{
    /**
     * Normalizes a raw country string into `[iso2Code, displayName]`.
     *
     * @return array{0: string, 1: string}
     */
    public static function normalize(string $raw): array
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $raw));
        if ($clean === '') {
            return ['', ''];
        }
        $upper = strtoupper($clean);
        if (preg_match('/^[A-Z]{2}$/', $upper) === 1) {
            return [$upper, IsoCountryRegistryData::ENGLISH_NAMES[$upper] ?? $upper];
        }

        $iso = IsoCountryCatalog::normalizeToCode($clean);

        return [$iso, $clean];
    }

    /**
     * Returns an English display name for an ISO-3166-1 alpha-2 country code.
     */
    public static function displayNameForCode(string $code): string
    {
        $upper = strtoupper(trim($code));

        return IsoCountryRegistryData::ENGLISH_NAMES[$upper] ?? $upper;
    }
}
