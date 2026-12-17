<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Formatter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Closure;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Universal Date and Time Formatter.
 *
 * Formats database datetime/date/time values into configured presentation formats:
 * - datetime_seconds:  YYYY-MM-DD HH:mm:ss (default)
 * - datetime_short:    YYYY-MM-DD HH:mm
 * - date_only:         YYYY-MM-DD
 * - time_only:         HH:mm:ss
 * - time_short:        HH:mm
 * - relative:          Locale-aware relative time via i18n translation keys with English defaults
 * - full_microseconds: YYYY-MM-DD HH:mm:ss.uuuuuu
 * - custom format:     Any valid PHP date format string
 *
 * @package App\Core\Engine\Application\Formatter
 */
final class DateTimeFormatter
{
    public const string DEFAULT_LOCALE = 'en';
    public const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';
    public const string FORMAT_DATETIME_SECONDS = 'datetime_seconds';
    public const string FORMAT_DATETIME_SHORT = 'datetime_short';
    public const string FORMAT_DATE_ONLY = 'date_only';
    public const string FORMAT_TIME_ONLY = 'time_only';
    public const string FORMAT_TIME_SHORT = 'time_short';
    public const string FORMAT_RELATIVE = 'relative';
    public const string FORMAT_FULL_MICROSECONDS = 'full_microseconds';

    private const string ZERO_DATETIME = '0000-00-00 00:00:00';
    private const string ZERO_DATE = '0000-00-00';
    private const string LOCALE_PATTERN = '/^[a-z]{2}(?:[_-][a-z]{2})?$/iD';

    private static ?string $defaultLocale = null;

    /** @var (Closure(string, array<string, int|string>, string): string)|null */
    private static ?Closure $translator = null;

    public static function setDefaultLocale(?string $locale): void
    {
        if ($locale === null || trim($locale) === '') {
            self::$defaultLocale = null;

            return;
        }

        $normalized = strtolower(trim($locale));
        self::$defaultLocale = preg_match(self::LOCALE_PATTERN, $normalized) === 1 ? $normalized : null;
    }

    /**
     * Registers an optional locale-aware translator callback `fn(string $key, array $params, string $locale): string`.
     *
     * @param (Closure(string, array<string, int|string>, string): string)|null $translator
     */
    public static function setTranslator(?Closure $translator): void
    {
        self::$translator = $translator;
    }

    public static function resolveActiveLocale(?string $explicitLocale = null): string
    {
        if ($explicitLocale !== null) {
            $trimmed = strtolower(trim($explicitLocale));
            if ($trimmed !== '' && preg_match(self::LOCALE_PATTERN, $trimmed) === 1) {
                return $trimmed;
            }
        }

        return self::$defaultLocale ?? self::DEFAULT_LOCALE;
    }

    /**
     * Formats a raw datetime value into the specified presentation format.
     *
     * @param mixed       $value   Raw database or timestamp value.
     * @param string      $format  Desired display format mode or PHP format pattern.
     * @param string|null $locale  Optional target locale (defaults to active context locale).
     * @param bool        $wrapTag Whether to wrap relative output in HTML <time> tag.
     * @return string Formatted date string or empty string if invalid/null.
     */
    public static function format(
        mixed $value,
        string $format = self::FORMAT_DATETIME_SECONDS,
        ?string $locale = null,
        bool $wrapTag = false,
    ): string {
        if ($value === null || $value === '' || $value === self::ZERO_DATETIME || $value === self::ZERO_DATE) {
            return '';
        }

        $date = self::parse($value);
        if ($date === null) {
            return (string) $value;
        }

        return match ($format) {
            self::FORMAT_DATETIME_SECONDS    => $date->format(self::SQL_DATETIME_FORMAT),
            self::FORMAT_DATETIME_SHORT      => $date->format('Y-m-d H:i'),
            self::FORMAT_DATE_ONLY           => $date->format('Y-m-d'),
            self::FORMAT_TIME_ONLY           => $date->format('H:i:s'),
            self::FORMAT_TIME_SHORT          => $date->format('H:i'),
            self::FORMAT_FULL_MICROSECONDS   => $date->format('Y-m-d H:i:s.u'),
            self::FORMAT_RELATIVE, 'time_ago' => self::formatRelative($date, $locale, $wrapTag),
            default                          => $date->format($format),
        };
    }

    /**
     * Parses various raw date representations into a DateTimeImmutable instance.
     * Date-only formats reset time components strictly to 00:00:00 via leading `!`.
     */
    public static function parse(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (is_int($value) || (is_string($value) && ctype_digit(trim($value)) && (int) trim($value) > 0)) {
            return (new DateTimeImmutable())->setTimestamp((int) $value);
        }

        return self::parseFromString((string) $value);
    }

    private static function parseFromString(string $raw): ?DateTimeImmutable
    {
        $str = trim($raw);
        if ($str === '' || $str === self::ZERO_DATETIME || $str === self::ZERO_DATE) {
            return null;
        }

        $normalized = str_replace('T', ' ', $str);
        $formats = ['!Y-m-d H:i:s.u', '!' . self::SQL_DATETIME_FORMAT, '!Y-m-d H:i', '!Y-m-d'];
        $result = null;
        foreach ($formats as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $normalized);
            if ($dt !== false) {
                $result = $dt;
                break;
            }
        }

        if ($result === null) {
            try {
                $result = new DateTimeImmutable($normalized);
            } catch (\Exception) {
                $result = null;
            }
        }

        return $result;
    }

    /**
     * Formats a datetime into locale-aware relative time via i18n keys with English fallback.
     *
     * @param DateTimeInterface $date       The datetime to format.
     * @param string|null       $locale     Optional target locale (defaults to active context locale).
     * @param bool              $wrapTag    Whether to wrap output in <time> HTML tag.
     * @param (Closure(string, array<string, int|string>, string): string)|null $translator Optional override.
     * @param int|null          $referenceTs Optional reference UNIX timestamp (defaults to current time).
     */
    public static function formatRelative(
        DateTimeInterface $date,
        ?string $locale = null,
        bool $wrapTag = false,
        ?Closure $translator = null,
        ?int $referenceTs = null,
    ): string {
        $effectiveLocale = self::resolveActiveLocale($locale);
        $nowTs = $referenceTs ?? (new DateTimeImmutable())->getTimestamp();
        $diff = $nowTs - $date->getTimestamp();
        $isFuture = $diff < 0;
        $absDiff = abs($diff);

        [$key, $count, $fallback] = self::resolveRelativeDescriptor($absDiff, $isFuture);
        $activeTranslator = $translator ?? self::$translator;
        $text = $fallback;
        if ($activeTranslator !== null) {
            $translated = trim((string) $activeTranslator($key, ['count' => $count], $effectiveLocale));
            if ($translated !== '' && $translated !== $key) {
                $text = strtr($translated, ['{count}' => (string) $count, '%count%' => (string) $count]);
            }
        }

        if (!$wrapTag) {
            return $text;
        }

        $iso = $date->format(self::SQL_DATETIME_FORMAT);

        return sprintf(
            '<time datetime="%s" title="%s">%s</time>',
            htmlspecialchars($iso, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($iso, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
        );
    }

    /**
     * Resolves canonical relative-time translation key, numeric count, and English fallback label.
     *
     * @return array{0: string, 1: int, 2: string}
     */
    private static function resolveRelativeDescriptor(int $diff, bool $isFuture): array
    {
        if ($diff < 45) {
            return $isFuture
                ? ['datetime.relative.in_a_moment', 0, 'in a moment']
                : ['datetime.relative.just_now', 0, 'just now'];
        }

        [$unitKey, $amount, $singular, $plural, $compact] = self::resolveRelativeBucket($diff);
        $key = $isFuture ? "datetime.relative.in_{$unitKey}" : "datetime.relative.{$unitKey}_ago";
        $unitWord = $amount === 1 ? $singular : $plural;
        $label = $compact ? "{$amount}{$singular}" : sprintf('%d %s', $amount, $unitWord);
        $fallback = $isFuture ? "in {$label}" : "{$label} ago";

        return [$key, $amount, $fallback];
    }

    /**
     * @return array{0: string, 1: int, 2: string, 3: string, 4: bool} [unitKey, amount, singular, plural, compact]
     */
    private static function resolveRelativeBucket(int $diff): array
    {
        if ($diff < 3600) {
            $bucket = ['minutes', max(1, (int) round($diff / 60)), 'm', 'm', true];
        } elseif ($diff < 86400) {
            $bucket = ['hours', (int) round($diff / 3600), 'hour', 'hours', false];
        } elseif ($diff < 2592000) {
            $bucket = ['days', (int) round($diff / 86400), 'day', 'days', false];
        } elseif ($diff < 31536000) {
            $bucket = ['months', (int) round($diff / 2592000), 'month', 'months', false];
        } else {
            $bucket = ['years', (int) round($diff / 31536000), 'year', 'years', false];
        }

        return $bucket;
    }
}
