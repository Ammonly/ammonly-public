<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IntlDateFormatter;

/**
 * Shared CLDR Slavic/English plural suffix resolver and locale/timezone-aware long date formatter.
 *
 * @package App\Core\Translation\Domain\Support
 */
final readonly class LocalePluralAndDateFormatter
{
    /** @var list<string> Locales using Slavic 3-form (`one` / `few` / `many`) integer plural rules. */
    private const array SLAVIC_PLURAL_LANGS = ['pl', 'cs', 'sk', 'uk'];

    /**
     * Resolves CLDR plural category suffix (`one`, `few`, `many`) for a numeric count and locale.
     */
    public static function resolvePluralSuffix(int|float $count, string $locale = 'pl'): string
    {
        if (is_float($count) && (!is_finite($count) || floor($count) !== $count)) {
            return 'many';
        }

        $abs = abs((int) $count);
        if ($abs === 1) {
            return 'one';
        }

        $lang = strtolower(substr(trim($locale), 0, 2));
        $isSlavicFew = in_array($lang, self::SLAVIC_PLURAL_LANGS, true)
            && ($abs % 10) >= 2
            && ($abs % 10) <= 4
            && !(($abs % 100) >= 12 && ($abs % 100) <= 14);

        return $isSlavicFew ? 'few' : 'many';
    }

    /**
     * Formats a date as a localized long header string (e.g. `czwartek, 17 grudnia` / `Thursday, 17 December`).
     *
     * @param (callable(string): string)|null $wordTranslator Optional fallback word translator when `ext-intl` fails.
     */
    public static function formatLongDate(
        DateTimeInterface|int|string|null $date = 'now',
        ?string $timezone = null,
        string $locale = 'en',
        ?callable $wordTranslator = null,
    ): string {
        $tz = self::resolveTimezone($timezone);
        $dt = self::resolveDateTime($date, $tz);
        $icuLocale = self::resolveIcuLocale($locale);

        if (class_exists(IntlDateFormatter::class)) {
            $formatter = new IntlDateFormatter(
                $icuLocale,
                IntlDateFormatter::FULL,
                IntlDateFormatter::NONE,
                $tz->getName(),
                IntlDateFormatter::GREGORIAN,
                'EEEE, d MMMM'
            );
            $formatted = $formatter->format($dt);
            if (is_string($formatted) && $formatted !== '') {
                return $formatted;
            }
        }

        $tr = $wordTranslator ?? static fn(string $word): string => $word;
        $weekday = $tr($dt->format('l'));
        $month = $tr($dt->format('F'));

        return sprintf('%s, %s %s', $weekday, $dt->format('j'), $month);
    }

    private static function resolveTimezone(?string $timezone): DateTimeZone
    {
        $candidate = trim((string) $timezone);
        if ($candidate !== '') {
            $opened = @timezone_open($candidate);
            if ($opened instanceof DateTimeZone) {
                return $opened;
            }
        }

        $defaultName = date_default_timezone_get();
        $defaultTz = $defaultName !== '' ? @timezone_open($defaultName) : false;

        return $defaultTz instanceof DateTimeZone ? $defaultTz : new DateTimeZone('UTC');
    }

    private static function resolveDateTime(
        DateTimeInterface|int|string|null $date,
        DateTimeZone $tz,
    ): DateTimeImmutable {
        if ($date instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($date)->setTimezone($tz);
        }
        if (is_int($date) || (is_string($date) && preg_match('/^-?\d+$/', trim($date)) === 1)) {
            return (new DateTimeImmutable('@' . trim((string) $date)))->setTimezone($tz);
        }
        $parsed = (is_string($date) && trim($date) !== '' && strtolower(trim($date)) !== 'now')
            ? date_create_immutable(trim($date), $tz)
            : false;

        return $parsed instanceof DateTimeImmutable
            ? $parsed->setTimezone($tz)
            : new DateTimeImmutable('now', $tz);
    }

    private static function resolveIcuLocale(string $locale): string
    {
        $clean = strtolower(str_replace('-', '_', trim($locale)));
        if (str_starts_with($clean, 'pl')) {
            return 'pl_PL';
        }
        if ($clean === '' || str_starts_with($clean, 'en')) {
            return 'en_GB';
        }

        return preg_match('/^[a-z]{2}(?:_[a-z]{2})?$/', $clean) === 1 ? $clean : 'en_GB';
    }
}
