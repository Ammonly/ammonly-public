<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Resolves localized invoice & KSeF phrases from `resources/translations/{locale}/invoices.php`.
 *
 * Uses strict locale whitelisting (`pl`, `en`) and in-memory caching.
 */
final class InvoiceTranslationResolver
{
    private const array SUPPORTED_LOCALES = ['pl', 'en'];

    /** @var array<string, array<string, string>> */
    private static array $catalogCache = [];

    public static function translate(string $key, string $fallback, string $locale = 'pl'): string
    {
        $normalizedLocale = self::normalizeLocale($locale);
        $catalog = self::loadCatalog($normalizedLocale);
        $translated = $catalog[$key] ?? null;

        return is_string($translated) && $translated !== '' ? $translated : $fallback;
    }

    public static function normalizeLocale(string $locale): string
    {
        $short = strtolower(substr(trim($locale), 0, 2));

        return in_array($short, self::SUPPORTED_LOCALES, true) ? $short : 'en';
    }

    /**
     * @return array<string, string>
     */
    private static function loadCatalog(string $locale): array
    {
        if (isset(self::$catalogCache[$locale])) {
            return self::$catalogCache[$locale];
        }

        $root = dirname(__DIR__, 7);
        $path = $root . '/resources/translations/' . $locale . '/invoices.php';
        $loaded = is_file($path) ? require $path : null;

        /** @var array<string, string> $filtered */
        $filtered = is_array($loaded)
            ? array_filter($loaded, static fn(mixed $val): bool => is_string($val))
            : [];
        self::$catalogCache[$locale] = $filtered;

        return $filtered;
    }
}
