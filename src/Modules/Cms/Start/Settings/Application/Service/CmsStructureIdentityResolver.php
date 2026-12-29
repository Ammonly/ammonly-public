<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Start\Settings\Domain\Model\IsoCountryNormalizer;
use App\Modules\Cms\Start\Settings\Domain\Security\SafeCmsUrlSanitizer;
use JsonException;

/**
 * Normalizes organizational structure rows (`s_mod_structure_records`) and resolves
 * effective Storefront merchant identity & logo with strict fallback priority:
 * Shop Structure node -> `s_core_settings_records` -> environment -> safe fallback.
 *
 * @package App\Modules\Cms\Start\Settings\Application\Service
 *
 * @phpstan-type NormalizedStructureIdentity array{
 *     logo: string, name: string, tax_identifier: string, krs_number: string,
 *     regon_number: string, bdo_number: string, street: string, postal_code: string,
 *     city: string, country_code: string, country_name: string, email: string,
 *     phone: string, website: string, iban: string
 * }
 * @phpstan-type EffectiveMerchantIdentity array{
 *     logo: string, has_structure_logo: bool, logo_url: string, logo_light_url: string,
 *     logo_dark_url: string, company_name: string, company_tax_id: string, company_krs: string,
 *     company_regon: string, company_bdo: string, company_street: string, company_postal_code: string,
 *     company_city: string, company_country: string, company_country_display: string,
 *     contact_email: string, contact_phone: string, company_website: string, bank_iban: string
 * }
 */
final readonly class CmsStructureIdentityResolver
{
    private const string BARE_HOST_PATTERN =
        '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+(?::\d{1,5})?(?:\/\S*)?$/i';

    /**
     * Normalizes a raw `*_mod_structure_records` row into typed merchant identity values.
     *
     * @param array<string, mixed>|null $row
     * @return NormalizedStructureIdentity
     */
    public static function normalize(?array $row): array
    {
        if ($row === null || $row === []) {
            return self::emptyNormalizedIdentity();
        }

        [$countryCode, $countryName] = IsoCountryNormalizer::normalize(self::str($row, 'address_country'));

        return [
            'logo'           => self::sanitizeLocalAssetUrl(self::str($row, 'logo')),
            'name'           => self::str($row, 'name'),
            'tax_identifier' => self::str($row, 'tax_identifier'),
            'krs_number'     => self::str($row, 'krs_number'),
            'regon_number'   => self::str($row, 'regon_number'),
            'bdo_number'     => self::str($row, 'bdo_number'),
            'street'         => self::composeStreet(
                self::str($row, 'address_street'),
                self::str($row, 'address_building_number'),
                self::str($row, 'address_apartment_number')
            ),
            'postal_code'    => self::str($row, 'address_postal_code'),
            'city'           => self::str($row, 'address_city'),
            'country_code'   => $countryCode,
            'country_name'   => $countryName,
            'email'          => self::str($row, 'email'),
            'phone'          => self::str($row, 'phone'),
            'website'        => self::sanitizeWebsiteUrl(self::str($row, 'website')),
            'iban'           => self::extractPrimaryIban($row['invoice_bank_accounts_json'] ?? null),
        ];
    }

    /**
     * Resolves effective merchant identity & logo: Structure -> Settings -> Env -> Safe fallback.
     *
     * @param array<string, mixed>|null $structureRow
     * @param array<string, string>     $settings
     * @return EffectiveMerchantIdentity
     */
    public static function resolveMerchantIdentity(
        ?array $structureRow,
        array $settings,
        string $defaultLogoLight,
        string $defaultLogoDark,
    ): array {
        $struct = self::normalize($structureRow);
        [$countryCode, $countryDisplay] = self::resolveEffectiveCountry($struct, $settings);
        $taxId = self::pickValue(
            $struct['tax_identifier'],
            self::readSettingOrEnv($settings, 'cms.company_tax_id', ''),
            self::readSettingOrEnv($settings, 'cms.company_nip', 'SHOP_SELLER_VAT_ID')
        );
        $logos = self::resolveEffectiveLogos($struct['logo'], $settings, $defaultLogoLight, $defaultLogoDark);

        return [
            'logo'                    => $struct['logo'],
            'has_structure_logo'      => $struct['logo'] !== '',
            'logo_url'                => $logos['logo_url'],
            'logo_light_url'          => $logos['logo_light_url'],
            'logo_dark_url'           => $logos['logo_dark_url'],
            'company_name'            => self::pickValue(
                $struct['name'],
                self::readSettingOrEnv($settings, 'cms.company_name', 'SHOP_SELLER_NAME')
            ),
            'company_tax_id'          => $taxId,
            'company_krs'             => self::pickValue(
                $struct['krs_number'],
                self::readSettingOrEnv($settings, 'cms.company_krs', '')
            ),
            'company_regon'           => self::pickValue(
                $struct['regon_number'],
                self::readSettingOrEnv($settings, 'cms.company_regon', '')
            ),
            'company_bdo'             => self::pickValue(
                $struct['bdo_number'],
                self::readSettingOrEnv($settings, 'cms.company_bdo', '')
            ),
            'company_street'          => self::pickValue(
                $struct['street'],
                self::readSettingOrEnv($settings, 'cms.company_street', 'SHOP_SELLER_STREET')
            ),
            'company_postal_code'     => self::pickValue(
                $struct['postal_code'],
                self::readSettingOrEnv($settings, 'cms.company_postal_code', 'SHOP_SELLER_POSTAL_CODE')
            ),
            'company_city'            => self::pickValue(
                $struct['city'],
                self::readSettingOrEnv($settings, 'cms.company_city', 'SHOP_SELLER_CITY')
            ),
            'company_country'         => $countryCode,
            'company_country_display' => $countryDisplay,
            'contact_email'           => self::pickValue(
                $struct['email'],
                self::readSettingOrEnv($settings, 'cms.contact_email', 'SHOP_CONTACT_EMAIL')
            ),
            'contact_phone'           => self::pickValue(
                $struct['phone'],
                self::readSettingOrEnv($settings, 'cms.contact_phone', 'SHOP_CONTACT_PHONE')
            ),
            'company_website'         => self::pickValue(
                $struct['website'],
                self::sanitizeWebsiteUrl(self::readSettingOrEnv($settings, 'cms.company_website', ''))
            ),
            'bank_iban'               => self::pickValue(
                $struct['iban'],
                self::readSettingOrEnv($settings, 'cms.bank_iban', '')
            ),
        ];
    }

    /**
     * Validates a local root-relative asset URL (`/assets/...`, `/uploads/...`).
     */
    public static function sanitizeLocalAssetUrl(string $rawUrl, string $fallback = ''): string
    {
        $clean = trim($rawUrl);
        $decoded = rawurldecode($clean);
        $isValid = $clean !== ''
            && str_starts_with($clean, '/')
            && !str_starts_with($clean, '//')
            && !str_starts_with($decoded, '//')
            && !str_contains($clean, '\\')
            && !str_contains($decoded, '\\')
            && !str_contains($clean, '..')
            && !str_contains($decoded, '..')
            && preg_match('/[\x00-\x20\x7F<>"\']/', $clean) !== 1;

        return $isValid ? $clean : $fallback;
    }

    /**
     * Sanitizes a merchant website URL, allowing strictly `http(s)://...` or clean bare hostnames.
     */
    public static function sanitizeWebsiteUrl(string $rawUrl): string
    {
        $clean = trim($rawUrl);
        if ($clean === '' || preg_match('/[\x00-\x20\x7F<>"\']/', $clean) === 1) {
            return '';
        }
        $candidate = match (true) {
            preg_match('#^https?://[a-z0-9]#i', $clean) === 1 => $clean,
            preg_match(self::BARE_HOST_PATTERN, $clean) === 1 => 'https://' . $clean,
            default => '',
        };

        return $candidate !== '' ? SafeCmsUrlSanitizer::sanitize($candidate, '') : '';
    }

    /**
     * Extracts the primary default/active IBAN from `invoice_bank_accounts_json`.
     */
    public static function extractPrimaryIban(mixed $rawJson): string
    {
        $decoded = self::decodeBankAccounts($rawJson);
        if ($decoded === []) {
            return '';
        }
        if (!array_is_list($decoded)) {
            return self::extractIbanFromEntry($decoded);
        }

        $selectedIban = '';
        foreach ($decoded as $entry) {
            $iban = self::extractIbanFromEntry($entry);
            if ($iban === '') {
                continue;
            }
            if (is_array($entry) && (!empty($entry['is_default']) || !empty($entry['default']))) {
                $selectedIban = $iban;
                break;
            }
            if ($selectedIban === '') {
                $selectedIban = $iban;
            }
        }

        return $selectedIban;
    }

    /**
     * @param NormalizedStructureIdentity $struct
     * @param array<string, string>       $settings
     * @return array{0: string, 1: string}
     */
    private static function resolveEffectiveCountry(array $struct, array $settings): array
    {
        if ($struct['country_code'] !== '' || $struct['country_name'] !== '') {
            return [$struct['country_code'], $struct['country_name']];
        }
        $raw = self::readSettingOrEnv($settings, 'cms.company_country', 'SHOP_SELLER_COUNTRY');
        if ($raw === '') {
            return ['', ''];
        }
        [$code, $name] = IsoCountryNormalizer::normalize($raw);

        return [$code, $code !== '' ? $name : ''];
    }

    /**
     * @param array<string, string> $settings
     * @return array{logo_url: string, logo_light_url: string, logo_dark_url: string}
     */
    private static function resolveEffectiveLogos(
        string $structureLogo,
        array $settings,
        string $defaultLogoLight,
        string $defaultLogoDark,
    ): array {
        if ($structureLogo !== '') {
            return [
                'logo_url'       => $structureLogo,
                'logo_light_url' => $structureLogo,
                'logo_dark_url'  => $structureLogo,
            ];
        }
        $cfgLight = self::sanitizeLocalAssetUrl($settings['cms.logo_light_url'] ?? '', '');
        $cfgDark = self::sanitizeLocalAssetUrl($settings['cms.logo_dark_url'] ?? '', '');

        return [
            'logo_url'       => self::pickValue($cfgLight, $cfgDark, $defaultLogoLight),
            'logo_light_url' => $cfgLight !== '' ? $cfgLight : $defaultLogoLight,
            'logo_dark_url'  => $cfgDark !== '' ? $cfgDark : $defaultLogoDark,
        ];
    }

    private static function composeStreet(string $street, string $building, string $apartment): string
    {
        $buildingApt = $building;
        if ($apartment !== '') {
            $buildingApt = $building !== '' ? $building . '/' . $apartment : $apartment;
        }
        if ($street !== '' && $buildingApt !== '') {
            return $street . ' ' . $buildingApt;
        }

        return $street !== '' ? $street : $buildingApt;
    }

    /** @return array<mixed> */
    private static function decodeBankAccounts(mixed $rawJson): array
    {
        if (is_array($rawJson)) {
            return $rawJson;
        }
        $result = [];
        if (is_string($rawJson) && trim($rawJson) !== '') {
            try {
                $decoded = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
                if (is_array($decoded)) {
                    $result = $decoded;
                }
            } catch (JsonException) {
                $result = [];
            }
        }

        return $result;
    }

    private static function extractIbanFromEntry(mixed $entry): string
    {
        if (is_string($entry)) {
            return trim($entry);
        }
        if (!is_array($entry) || !self::isEntryActive($entry)) {
            return '';
        }

        return self::pickValue(
            self::str($entry, 'iban'),
            self::str($entry, 'account_number'),
            self::str($entry, 'bank_account')
        );
    }

    /** @param array<mixed> $entry */
    private static function isEntryActive(array $entry): bool
    {
        if (array_key_exists('is_active', $entry) && !((bool) $entry['is_active'])) {
            return false;
        }
        $status = strtolower(trim(is_scalar($entry['status'] ?? null) ? (string) $entry['status'] : ''));

        return $status === '' || $status === 'active';
    }

    /** @param array<string, string> $settings */
    public static function readSettingOrEnv(array $settings, string $key, string $envKey): string
    {
        $dbVal = trim($settings[$key] ?? '');
        if ($dbVal !== '') {
            return $dbVal;
        }
        if ($envKey !== '') {
            $envVal = $_ENV[$envKey] ?? getenv($envKey);
            if (is_string($envVal) && trim($envVal) !== '') {
                return trim($envVal);
            }
        }

        return '';
    }

    private static function pickValue(string ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    /** @param array<mixed> $row */
    private static function str(array $row, string $key): string
    {
        return is_scalar($row[$key] ?? null) ? trim((string) $row[$key]) : '';
    }

    /** @return NormalizedStructureIdentity */
    private static function emptyNormalizedIdentity(): array
    {
        return [
            'logo' => '', 'name' => '', 'tax_identifier' => '', 'krs_number' => '',
            'regon_number' => '', 'bdo_number' => '', 'street' => '', 'postal_code' => '',
            'city' => '', 'country_code' => '', 'country_name' => '', 'email' => '',
            'phone' => '', 'website' => '', 'iban' => '',
        ];
    }
}
