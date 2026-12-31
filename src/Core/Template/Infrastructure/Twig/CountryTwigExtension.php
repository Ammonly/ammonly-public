<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Country\IsoCountryCatalog;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Extension\AttributeExtension;

/**
 * Twig helper functions and filters for ISO 3166-1 Country Picker (`#6016`),
 * localized country names, and local SVG flag asset resolution.
 *
 * @package App\Core\Template\Infrastructure\Twig
 */
final class CountryTwigExtension extends AttributeExtension
{
    /**
     * @param list<string>|null $allowedCodes
     * @return array<string, string>
     */
    #[AsTwigFunction('iso_countries', alwaysAllowedInSandbox: true)]
    public static function getIsoCountries(string $locale = 'en', ?array $allowedCodes = null): array
    {
        return IsoCountryCatalog::optionsForLocale($locale, $allowedCodes);
    }

    #[AsTwigFilter('country_code', alwaysAllowedInSandbox: true)]
    #[AsTwigFunction('country_code', alwaysAllowedInSandbox: true)]
    public static function normalizeCountryCode(mixed $value): string
    {
        return is_scalar($value) ? IsoCountryCatalog::normalizeToCode((string) $value) : '';
    }

    #[AsTwigFilter('country_name', alwaysAllowedInSandbox: true)]
    #[AsTwigFunction('country_name', alwaysAllowedInSandbox: true)]
    public static function formatCountryName(mixed $value, string $locale = 'en'): string
    {
        return is_scalar($value) ? IsoCountryCatalog::displayName((string) $value, $locale) : '';
    }

    #[AsTwigFilter('country_flag_url', alwaysAllowedInSandbox: true)]
    #[AsTwigFunction('country_flag_url', alwaysAllowedInSandbox: true)]
    public static function resolveCountryFlagUrl(mixed $value): string
    {
        return is_scalar($value) ? IsoCountryCatalog::flagAssetPath((string) $value) : '';
    }
}
