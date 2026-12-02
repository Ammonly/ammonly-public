<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Centralized Storefront preference resolver determining `(locale, currency, country)`
 * strictly via the 3-tier fallback chain:
 * 1. Explicit Visitor Choice (`?lang` / `?currency` / `?country`, session, or functional cookie — ONLY if active)
 * 2. Browser `Accept-Language` Hint (language / regional subtag — ONLY if active on the tier)
 * 3. Panel Tier Default (`shop.default_locale`, `is_base = 1` currency, `shop.default_country`)
 */
final readonly class StorefrontVisitorPreferenceResolver
{
    /** @var array<string, string> */
    private const array REGION_TO_CURRENCY = [
        'AT' => 'EUR', 'BE' => 'EUR', 'CY' => 'EUR', 'DE' => 'EUR', 'EE' => 'EUR',
        'ES' => 'EUR', 'FI' => 'EUR', 'FR' => 'EUR', 'GR' => 'EUR', 'HR' => 'EUR',
        'IE' => 'EUR', 'IT' => 'EUR', 'LT' => 'EUR', 'LU' => 'EUR', 'LV' => 'EUR',
        'MT' => 'EUR', 'NL' => 'EUR', 'PT' => 'EUR', 'SI' => 'EUR', 'SK' => 'EUR',
        'US' => 'USD', 'GB' => 'GBP', 'CH' => 'CHF', 'LI' => 'CHF', 'PL' => 'PLN',
        'CZ' => 'CZK', 'SE' => 'SEK', 'NO' => 'NOK', 'DK' => 'DKK', 'HU' => 'HUF',
        'RO' => 'RON', 'BG' => 'BGN', 'IS' => 'ISK',
    ];

    /** @var array<string, string> */
    private const array LANGUAGE_TO_COUNTRY = [
        'pl' => 'PL', 'cs' => 'CZ', 'sk' => 'SK', 'hu' => 'HU', 'sv' => 'SE',
        'da' => 'DK', 'fi' => 'FI', 'ro' => 'RO', 'bg' => 'BG', 'lt' => 'LT',
        'lv' => 'LV', 'et' => 'EE', 'sl' => 'SI', 'hr' => 'HR', 'is' => 'IS',
        'nb' => 'NO', 'nn' => 'NO', 'no' => 'NO',
    ];

    /** @var array<string, string> */
    private const array LANGUAGE_TO_CURRENCY = [
        'pl' => 'PLN', 'cs' => 'CZK', 'hu' => 'HUF', 'sv' => 'SEK',
        'da' => 'DKK', 'ro' => 'RON', 'bg' => 'BGN', 'nb' => 'NOK', 'no' => 'NOK',
    ];

    private StorefrontConfigService $configService;
    private StorefrontCurrencyService $currencyService;

    public function __construct(
        ?StorefrontConfigService $configService = null,
        ?StorefrontCurrencyService $currencyService = null,
        private ?SessionInterface $session = null
    ) {
        $this->configService = $configService ?? new StorefrontConfigService();
        $this->currencyService = $currencyService ?? new StorefrontCurrencyService(null, $this->configService);
    }

    /**
     * @param ?list<string> $allowedLocalesOverride
     * @return array{
     *     locale: string,
     *     currency: string,
     *     country: string,
     *     requested_locale: ?string,
     *     requested_currency: ?string,
     *     requested_country: ?string
     * }
     */
    public function resolve(
        ServerRequestInterface $request,
        bool $denyPrefCookies = false,
        ?array $allowedLocalesOverride = null
    ): array {
        $allowedLocales = $allowedLocalesOverride !== null && $allowedLocalesOverride !== []
            ? array_values(array_map('strtolower', $allowedLocalesOverride))
            : $this->configService->allowedLocales();
        $activeCurrencies = array_values(array_map(
            static fn(array $c): string => $c['code'],
            $this->currencyService->listActiveCurrencies()
        ));
        $shippableCountries = $this->configService->shippableCountries();
        $acceptTags = $this->parseAcceptLanguageHeader($request->getHeaderLine('Accept-Language'));

        [$locale, $reqLocale] = $this->resolveLocale($request, $allowedLocales, $acceptTags, $denyPrefCookies);
        [$currency, $reqCurrency] = $this->resolveCurrency($request, $activeCurrencies, $acceptTags, $denyPrefCookies);
        [$country, $reqCountry] = $this->resolveCountry($request, $shippableCountries, $acceptTags, $denyPrefCookies);

        return [
            'locale'             => $locale,
            'currency'           => $currency,
            'country'            => $country,
            'requested_locale'   => $reqLocale,
            'requested_currency' => $reqCurrency,
            'requested_country'  => $reqCountry,
        ];
    }

    public function resolveActiveCurrency(ServerRequestInterface $request, bool $denyPrefCookies = false): string
    {
        return $this->resolve($request, $denyPrefCookies)['currency'];
    }

    public function resolveActiveCountry(ServerRequestInterface $request, bool $denyPrefCookies = false): string
    {
        return $this->resolve($request, $denyPrefCookies)['country'];
    }

    /**
     * @param list<string> $allowed
     * @param list<array{lang: string, region: string}> $acceptTags
     * @return array{0: string, 1: ?string}
     */
    private function resolveLocale(
        ServerRequestInterface $request,
        array $allowed,
        array $acceptTags,
        bool $denyPrefCookies
    ): array {
        $query = $request->getQueryParams();
        $reqLocale = $this->matchLocale((string) ($query['lang'] ?? $query['locale'] ?? ''), $allowed);
        if ($reqLocale !== null) {
            return [$reqLocale, $reqLocale];
        }
        $resolved = $this->readStoredChoice(
            $request,
            ['ammonly_shop_locale', 'shop_locale', 'locale_shop', 'ammonly_locale', 'shop_lang'],
            ['shop_locale', 'app_locale', 'locale'],
            $denyPrefCookies,
            fn(string $v): ?string => $this->matchLocale($v, $allowed)
        ) ?? $this->detectLocaleHint($acceptTags, $allowed);
        if ($resolved === null) {
            $tierDefault = strtolower($this->configService->defaultLocale());
            $resolved = in_array($tierDefault, $allowed, true) ? $tierDefault : ($allowed[0] ?? 'en');
        }

        return [$resolved, null];
    }

    /**
     * @param list<string> $activeCurrencies
     * @param list<array{lang: string, region: string}> $acceptTags
     * @return array{0: string, 1: ?string}
     */
    private function resolveCurrency(
        ServerRequestInterface $request,
        array $activeCurrencies,
        array $acceptTags,
        bool $denyPrefCookies
    ): array {
        $query = $request->getQueryParams();
        $reqCurr = $this->matchAllowedUpper((string) ($query['currency'] ?? ''), $activeCurrencies);
        if ($reqCurr !== null) {
            return [$reqCurr, $reqCurr];
        }
        $resolved = $this->readStoredChoice(
            $request,
            ['ammonly_currency', 'shop_currency', 'currency_shop'],
            ['shop_currency', 'ammonly_currency'],
            $denyPrefCookies,
            fn(string $v): ?string => $this->matchAllowedUpper($v, $activeCurrencies)
        ) ?? $this->detectCurrencyHint($acceptTags, $activeCurrencies)
          ?? $this->currencyService->resolveBaseCurrencyCode();

        return [$resolved, null];
    }

    /**
     * @param list<string> $shippableCountries
     * @param list<array{lang: string, region: string}> $acceptTags
     * @return array{0: string, 1: ?string}
     */
    private function resolveCountry(
        ServerRequestInterface $request,
        array $shippableCountries,
        array $acceptTags,
        bool $denyPrefCookies
    ): array {
        $query = $request->getQueryParams();
        $reqCountry = $this->matchAllowedUpper((string) ($query['country'] ?? ''), $shippableCountries);
        if ($reqCountry !== null) {
            return [$reqCountry, $reqCountry];
        }
        $resolved = $this->readStoredChoice(
            $request,
            ['shop_country', 'country_shop'],
            ['shop_country'],
            $denyPrefCookies,
            fn(string $v): ?string => $this->matchAllowedUpper($v, $shippableCountries)
        ) ?? $this->detectCountryHint($acceptTags, $shippableCountries)
          ?? $this->configService->defaultCountry();

        return [$resolved, null];
    }

    /**
     * @param list<array{lang: string, region: string}> $acceptTags
     * @param list<string> $allowed
     */
    private function detectLocaleHint(array $acceptTags, array $allowed): ?string
    {
        foreach ($acceptTags as $tag) {
            if (in_array($tag['lang'], $allowed, true)) {
                return $tag['lang'];
            }
        }

        return null;
    }

    /**
     * @param list<array{lang: string, region: string}> $acceptTags
     * @param list<string> $activeCurrencies
     */
    private function detectCurrencyHint(array $acceptTags, array $activeCurrencies): ?string
    {
        foreach ($acceptTags as $tag) {
            $hinted = self::REGION_TO_CURRENCY[$tag['region']]
                ?? self::LANGUAGE_TO_CURRENCY[$tag['lang']]
                ?? null;
            if ($hinted !== null && in_array($hinted, $activeCurrencies, true)) {
                return $hinted;
            }
        }

        return null;
    }

    /**
     * @param list<array{lang: string, region: string}> $acceptTags
     * @param list<string> $shippableCountries
     */
    private function detectCountryHint(array $acceptTags, array $shippableCountries): ?string
    {
        foreach ($acceptTags as $tag) {
            $hinted = $tag['region'] !== '' ? $tag['region'] : (self::LANGUAGE_TO_COUNTRY[$tag['lang']] ?? '');
            if ($hinted !== '' && ($shippableCountries === [] || in_array($hinted, $shippableCountries, true))) {
                return $hinted;
            }
        }

        return null;
    }

    /**
     * @param list<string> $cookieKeys
     * @param list<string> $sessionKeys
     * @param callable(string): ?string $matcher
     */
    private function readStoredChoice(
        ServerRequestInterface $request,
        array $cookieKeys,
        array $sessionKeys,
        bool $denyPrefCookies,
        callable $matcher
    ): ?string {
        if (!$denyPrefCookies) {
            $cookies = $request->getCookieParams();
            foreach ($cookieKeys as $cookieKey) {
                $hit = $matcher((string) ($cookies[$cookieKey] ?? ''));
                if ($hit !== null) {
                    return $hit;
                }
            }
        }
        foreach ($this->session !== null ? $sessionKeys : [] as $sessionKey) {
            $hit = $matcher((string) ($this->session->get($sessionKey) ?? ''));
            if ($hit !== null) {
                return $hit;
            }
        }

        return null;
    }

    /** @param list<string> $allowed */
    private function matchLocale(string $raw, array $allowed): ?string
    {
        $base = explode('-', str_replace('_', '-', strtolower(trim($raw))), 2)[0];

        return ($base !== '' && in_array($base, $allowed, true)) ? $base : null;
    }

    /** @param list<string> $allowed */
    private function matchAllowedUpper(string $raw, array $allowed): ?string
    {
        $clean = strtoupper(trim($raw));

        return ($clean !== '' && in_array($clean, $allowed, true)) ? $clean : null;
    }

    /**
     * @return list<array{lang: string, region: string}>
     */
    private function parseAcceptLanguageHeader(string $header): array
    {
        if (trim($header) === '') {
            return [];
        }
        $entries = [];
        foreach (explode(',', $header) as $idx => $segment) {
            $parsed = $this->parseSingleAcceptSegment($segment, $idx);
            if ($parsed !== null) {
                $entries[] = $parsed;
            }
        }
        usort(
            $entries,
            static fn(array $a, array $b): int => ($b['q'] <=> $a['q']) ?: ($a['idx'] <=> $b['idx'])
        );

        return array_values(array_map(
            static fn(array $e): array => ['lang' => $e['lang'], 'region' => $e['region']],
            $entries
        ));
    }

    /**
     * @return ?array{lang: string, region: string, q: float, idx: int}
     */
    private function parseSingleAcceptSegment(string $segment, int $idx): ?array
    {
        $parts = explode(';', trim($segment), 2);
        $tag = str_replace('_', '-', trim($parts[0]));
        $weight = 1.0;
        if (isset($parts[1]) && preg_match('/q\s*=\s*(\d(?:\.\d+)?)/i', $parts[1], $m) === 1) {
            $weight = (float) $m[1];
        }
        if ($tag === '' || $tag === '*' || $weight <= 0.0) {
            return null;
        }
        $subtags = explode('-', $tag);
        $lang = strtolower(trim($subtags[0]));
        if (preg_match('/^[a-z]{2,3}$/', $lang) !== 1) {
            return null;
        }
        $region = $this->extractRegionSubtag(array_slice($subtags, 1));

        return ['lang' => $lang, 'region' => $region, 'q' => $weight, 'idx' => $idx];
    }

    /** @param list<string> $subtags */
    private function extractRegionSubtag(array $subtags): string
    {
        foreach ($subtags as $sub) {
            $cand = strtoupper(trim($sub));
            if (preg_match('/^[A-Z]{2}$/', $cand) === 1) {
                return $cand;
            }
        }

        return '';
    }
}
