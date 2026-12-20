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
 * Pure-Domain single source of truth for CLDR plural resolution, zero-date & multi-format date parsing,
 * safe timezone resolution, ICU locale mapping, and `IntlDateFormatter` date/datetime localization.
 *
 * @package App\Core\Translation\Domain\Support
 */
final readonly class LocalePluralAndDateFormatter
{
    public const string ZERO_DATE = '0000-00-00';
    public const string ZERO_DATETIME = '0000-00-00 00:00:00';
    public const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** @var list<string> Canonical deterministic SQL/ISO date-time parse patterns. */
    public const array PARSE_FORMATS = [
        '!Y-m-d H:i:s.u',
        '!Y-m-d H:i:s',
        '!Y-m-d H:i',
        '!Y-m-d',
    ];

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
     * Returns true when a raw value is null, blank, or an SQL zero-date (`0000-00-00*`).
     */
    public static function isZeroOrEmptyDate(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }
        if (!is_string($value)) {
            return false;
        }
        $trimmed = trim($value);

        return $trimmed === '' || str_starts_with($trimmed, self::ZERO_DATE);
    }

    /**
     * Parses a DateTimeInterface, positive UNIX timestamp, or SQL/ISO date string into DateTimeImmutable.
     * Returns null for null, blank, zero-date (`0000-00-00*`), or unparseable inputs.
     */
    public static function parseDateTime(mixed $value, ?DateTimeZone $tz = null): ?DateTimeImmutable
    {
        $instant = null;
        if ($value instanceof DateTimeInterface) {
            $instant = DateTimeImmutable::createFromInterface($value);
        } elseif (is_int($value) || (is_string($value) && ctype_digit(trim($value)) && (int) trim($value) > 0)) {
            $instant = (new DateTimeImmutable())->setTimestamp((int) trim((string) $value));
        } elseif (is_scalar($value) && !self::isZeroOrEmptyDate($value)) {
            $instant = self::parseDateString((string) $value, $tz);
        }

        return ($instant !== null && $tz !== null) ? $instant->setTimezone($tz) : $instant;
    }

    /**
     * Safely resolves a timezone identifier, falling back to `date_default_timezone_get()` and `UTC`.
     */
    public static function resolveTimezone(?string $timezone): DateTimeZone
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

    /**
     * Maps application locale codes (`pl` -> `pl_PL`, `en` -> `en_GB` 24h) to canonical ICU locale tags.
     */
    public static function resolveIcuLocale(string $locale): string
    {
        $clean = str_replace('-', '_', trim($locale));
        $lower = strtolower($clean);
        $resolved = 'en_GB';
        if (str_starts_with($lower, 'pl')) {
            $resolved = 'pl_PL';
        } elseif ($lower !== '' && !str_starts_with($lower, 'en')
            && preg_match('/^([a-z]{2})(?:_([a-z]{2}))?$/i', $clean, $matches) === 1
        ) {
            $resolved = isset($matches[2])
                ? strtolower($matches[1]) . '_' . strtoupper($matches[2])
                : strtolower($matches[1]);
        }

        return $resolved;
    }

    /**
     * Formats a date value (`short`|`medium`|`long`) using `IntlDateFormatter` with ISO `Y-m-d` fallback.
     */
    public static function formatLocalizedDate(
        DateTimeInterface|int|string|null $date,
        ?string $timezone = null,
        string $locale = 'en',
        string $dateStyle = 'medium',
    ): string {
        return self::formatIntl($date, $timezone, $locale, $dateStyle, 'none');
    }

    /**
     * Formats a date-time value (`short`|`medium`|`long`) using `IntlDateFormatter` with ISO 24h fallback.
     */
    public static function formatLocalizedDateTime(
        DateTimeInterface|int|string|null $date,
        ?string $timezone = null,
        string $locale = 'en',
        string $dateStyle = 'medium',
        string $timeStyle = 'short',
    ): string {
        return self::formatIntl($date, $timezone, $locale, $dateStyle, $timeStyle);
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
        if (is_string($date) && str_starts_with(trim($date), self::ZERO_DATE)) {
            return '';
        }
        $tz = self::resolveTimezone($timezone);
        $dt = self::resolveLongDateInstant($date, $tz);
        $icuLocale = self::resolveIcuLocale($locale);

        $formatted = false;
        if (class_exists(IntlDateFormatter::class)) {
            try {
                $formatter = new IntlDateFormatter(
                    $icuLocale,
                    IntlDateFormatter::FULL,
                    IntlDateFormatter::NONE,
                    $tz->getName(),
                    IntlDateFormatter::GREGORIAN,
                    'EEEE, d MMMM'
                );
                $formatted = $formatter->format($dt);
            } catch (\Exception|\ValueError) {
                $formatted = false;
            }
        }
        if (is_string($formatted) && $formatted !== '') {
            return $formatted;
        }

        $tr = $wordTranslator ?? static fn(string $word): string => $word;

        return sprintf('%s, %s %s', $tr($dt->format('l')), $dt->format('j'), $tr($dt->format('F')));
    }

    private static function formatIntl(
        DateTimeInterface|int|string|null $date,
        ?string $timezone,
        string $locale,
        string $dateStyle,
        string $timeStyle,
    ): string {
        if (self::isZeroOrEmptyDate($date)) {
            return '';
        }
        $dt = self::parseDateTime($date);
        if ($dt === null) {
            return is_scalar($date) ? (string) $date : '';
        }

        $tz = self::resolveTimezone($timezone);
        $icuLocale = self::resolveIcuLocale($locale);
        $formatted = false;
        if (class_exists(IntlDateFormatter::class)) {
            try {
                $dConst = self::resolveIntlStyleConst($dateStyle, false);
                $tConst = self::resolveIntlStyleConst($timeStyle, true);
                $formatted = (new IntlDateFormatter($icuLocale, $dConst, $tConst, $tz->getName()))->format($dt);
            } catch (\Exception|\ValueError) {
                $formatted = false;
            }
        }

        return (is_string($formatted) && $formatted !== '')
            ? $formatted
            : self::formatIsoFallback($dt->setTimezone($tz), $timeStyle);
    }

    private static function formatIsoFallback(DateTimeImmutable $shifted, string $timeStyle): string
    {
        $normTime = strtolower(trim($timeStyle));
        if ($normTime === 'none') {
            return $shifted->format('Y-m-d');
        }

        return in_array($normTime, ['medium', 'long', 'full'], true)
            ? $shifted->format(self::SQL_DATETIME_FORMAT)
            : $shifted->format('Y-m-d H:i');
    }

    private static function resolveIntlStyleConst(string $style, bool $allowNone): int
    {
        return match (strtolower(trim($style))) {
            'none' => $allowNone ? IntlDateFormatter::NONE : IntlDateFormatter::MEDIUM,
            'short' => IntlDateFormatter::SHORT,
            'long' => IntlDateFormatter::LONG,
            'full' => IntlDateFormatter::FULL,
            default => IntlDateFormatter::MEDIUM,
        };
    }

    private static function parseDateString(string $raw, ?DateTimeZone $tz): ?DateTimeImmutable
    {
        $normalized = str_replace('T', ' ', trim($raw));
        foreach (self::PARSE_FORMATS as $fmt) {
            $dt = $tz !== null
                ? DateTimeImmutable::createFromFormat($fmt, $normalized, $tz)
                : DateTimeImmutable::createFromFormat($fmt, $normalized);
            if ($dt instanceof DateTimeImmutable) {
                return $dt;
            }
        }

        $parsed = $tz !== null
            ? @date_create_immutable($normalized, $tz)
            : @date_create_immutable($normalized);
        if (!$parsed instanceof DateTimeImmutable) {
            return null;
        }

        return $tz !== null ? $parsed->setTimezone($tz) : $parsed;
    }

    private static function resolveLongDateInstant(
        DateTimeInterface|int|string|null $date,
        DateTimeZone $tz,
    ): DateTimeImmutable {
        $resolved = null;
        if ($date instanceof DateTimeInterface) {
            $resolved = DateTimeImmutable::createFromInterface($date);
        } elseif (is_int($date) || (is_string($date) && preg_match('/^-?\d+$/', trim($date)) === 1)) {
            $resolved = new DateTimeImmutable('@' . trim((string) $date));
        } elseif (is_string($date) && trim($date) !== '' && strtolower(trim($date)) !== 'now') {
            $resolved = self::parseDateString(trim($date), $tz);
        }

        return $resolved instanceof DateTimeImmutable
            ? $resolved->setTimezone($tz)
            : new DateTimeImmutable('now', $tz);
    }
}
