<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain normalizer mapping country names (EN/PL/DE/native) and ISO-3166-1 alpha-2 codes
 * into canonical `[isoCode, displayName]` pairs for storefront legal identity and fiscal exports.
 *
 * @package App\Modules\Cms\Start\Settings\Domain\Model
 */
final readonly class IsoCountryNormalizer
{
    private const array ISO_DISPLAY_NAMES = [
        'AT' => 'Austria', 'BE' => 'Belgium', 'BG' => 'Bulgaria', 'CA' => 'Canada',
        'CH' => 'Switzerland', 'CY' => 'Cyprus', 'CZ' => 'Czechia', 'DE' => 'Germany',
        'DK' => 'Denmark', 'EE' => 'Estonia', 'ES' => 'Spain', 'FI' => 'Finland',
        'FR' => 'France', 'GB' => 'United Kingdom', 'GR' => 'Greece', 'HR' => 'Croatia',
        'HU' => 'Hungary', 'IE' => 'Ireland', 'IS' => 'Iceland', 'IT' => 'Italy',
        'LI' => 'Liechtenstein', 'LT' => 'Lithuania', 'LU' => 'Luxembourg', 'LV' => 'Latvia',
        'MT' => 'Malta', 'NL' => 'Netherlands', 'NO' => 'Norway', 'PL' => 'Poland',
        'PT' => 'Portugal', 'RO' => 'Romania', 'SE' => 'Sweden', 'SI' => 'Slovenia',
        'SK' => 'Slovakia', 'UA' => 'Ukraine', 'US' => 'United States',
    ];

    private const array COUNTRY_ALIASES = [
        'austria' => 'AT', 'osterreich' => 'AT', 'oesterreich' => 'AT',
        'belgium' => 'BE', 'belgia' => 'BE', 'belgien' => 'BE', 'belgique' => 'BE',
        'bulgaria' => 'BG', 'bulgarien' => 'BG',
        'canada' => 'CA', 'kanada' => 'CA',
        'switzerland' => 'CH', 'szwajcaria' => 'CH', 'schweiz' => 'CH', 'suisse' => 'CH',
        'cyprus' => 'CY', 'cypr' => 'CY', 'zypern' => 'CY',
        'czechia' => 'CZ', 'czech republic' => 'CZ', 'czechy' => 'CZ', 'tschechien' => 'CZ', 'cesko' => 'CZ',
        'germany' => 'DE', 'deutschland' => 'DE', 'niemcy' => 'DE',
        'denmark' => 'DK', 'dania' => 'DK', 'danemark' => 'DK', 'danmark' => 'DK',
        'estonia' => 'EE', 'estland' => 'EE', 'eesti' => 'EE',
        'spain' => 'ES', 'hiszpania' => 'ES', 'spanien' => 'ES', 'espana' => 'ES',
        'finland' => 'FI', 'finlandia' => 'FI', 'finnland' => 'FI', 'suomi' => 'FI',
        'france' => 'FR', 'francja' => 'FR', 'frankreich' => 'FR',
        'united kingdom' => 'GB', 'great britain' => 'GB', 'uk' => 'GB',
        'wielka brytania' => 'GB', 'vereinigtes konigreich' => 'GB', 'grossbritannien' => 'GB',
        'greece' => 'GR', 'grecja' => 'GR', 'griechenland' => 'GR',
        'croatia' => 'HR', 'chorwacja' => 'HR', 'kroatien' => 'HR', 'hrvatska' => 'HR',
        'hungary' => 'HU', 'wegry' => 'HU', 'ungarn' => 'HU', 'magyarorszag' => 'HU',
        'ireland' => 'IE', 'irlandia' => 'IE', 'irland' => 'IE',
        'iceland' => 'IS', 'islandia' => 'IS', 'island' => 'IS',
        'italy' => 'IT', 'wlochy' => 'IT', 'italien' => 'IT', 'italia' => 'IT',
        'liechtenstein' => 'LI',
        'lithuania' => 'LT', 'litwa' => 'LT', 'litauen' => 'LT', 'lietuva' => 'LT',
        'luxembourg' => 'LU', 'luksemburg' => 'LU', 'luxemburg' => 'LU',
        'latvia' => 'LV', 'lotwa' => 'LV', 'lettland' => 'LV', 'latvija' => 'LV',
        'malta' => 'MT',
        'netherlands' => 'NL', 'holandia' => 'NL', 'niderlandy' => 'NL', 'niederlande' => 'NL', 'nederland' => 'NL',
        'norway' => 'NO', 'norwegia' => 'NO', 'norwegen' => 'NO', 'norge' => 'NO',
        'poland' => 'PL', 'polska' => 'PL', 'polen' => 'PL', 'rzeczpospolita polska' => 'PL',
        'portugal' => 'PT', 'portugalia' => 'PT',
        'romania' => 'RO', 'rumunia' => 'RO', 'rumanien' => 'RO',
        'sweden' => 'SE', 'szwecja' => 'SE', 'schweden' => 'SE', 'sverige' => 'SE',
        'slovenia' => 'SI', 'slowenia' => 'SI', 'slowenien' => 'SI', 'slovenija' => 'SI',
        'slovakia' => 'SK', 'slowacja' => 'SK', 'slowakei' => 'SK', 'slovensko' => 'SK',
        'ukraine' => 'UA', 'ukraina' => 'UA',
        'united states' => 'US', 'usa' => 'US', 'stany zjednoczone' => 'US', 'vereinigte staaten' => 'US',
    ];

    private const array DIACRITIC_MAP = [
        "\u{0105}" => 'a', "\u{0107}" => 'c', "\u{0119}" => 'e', "\u{0142}" => 'l',
        "\u{0144}" => 'n', "\u{00F3}" => 'o', "\u{015B}" => 's', "\u{017A}" => 'z',
        "\u{017C}" => 'z', "\u{00E4}" => 'a', "\u{00F6}" => 'o', "\u{00FC}" => 'u',
        "\u{00DF}" => 'ss', "\u{00E9}" => 'e', "\u{00E8}" => 'e', "\u{00EA}" => 'e',
        "\u{00E1}" => 'a', "\u{00ED}" => 'i', "\u{00FA}" => 'u', "\u{00F1}" => 'n',
        "\u{010D}" => 'c', "\u{0161}" => 's', "\u{017E}" => 'z', "\u{0159}" => 'r',
        "\u{011B}" => 'e', "\u{016F}" => 'u', "\u{00FD}" => 'y', "\u{0103}" => 'a',
        "\u{00E2}" => 'a', "\u{00EE}" => 'i', "\u{0219}" => 's', "\u{021B}" => 't',
        "\u{0151}" => 'o', "\u{0171}" => 'u',
    ];

    /**
     * Normalizes a raw country string into `[iso2Code, displayName]`.
     *
     * @return array{0: string, 1: string}
     */
    public static function normalize(string $raw): array
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $raw));
        if ($clean === '') {
            return ['', ''];
        }
        $upper = strtoupper($clean);
        if (preg_match('/^[A-Z]{2}$/', $upper) === 1) {
            return [$upper, self::ISO_DISPLAY_NAMES[$upper] ?? $upper];
        }
        $folded = self::foldKey($clean);

        return [self::COUNTRY_ALIASES[$folded] ?? '', $clean];
    }

    /**
     * Returns an English display name for an ISO-3166-1 alpha-2 country code.
     */
    public static function displayNameForCode(string $code): string
    {
        $upper = strtoupper(trim($code));

        return self::ISO_DISPLAY_NAMES[$upper] ?? $upper;
    }

    private static function foldKey(string $raw): string
    {
        $lower = mb_strtolower(trim($raw), 'UTF-8');
        $ascii = strtr($lower, self::DIACRITIC_MAP);

        return trim((string) preg_replace('/\s+/', ' ', $ascii));
    }
}
