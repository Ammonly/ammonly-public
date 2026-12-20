<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Translation\Domain\Support\LocalePluralAndDateFormatter;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Pure domain date/time formatting helper for FieldMetadata display formats and relative timestamps.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
final class FieldDateTimeFormatter
{
    public const string SQL_DATETIME_FORMAT = LocalePluralAndDateFormatter::SQL_DATETIME_FORMAT;
    public const string FORMAT_DATETIME_SECONDS = 'datetime_seconds';
    public const string FORMAT_DATETIME_SHORT = 'datetime_short';
    public const string FORMAT_DATE_ONLY = 'date_only';
    public const string FORMAT_TIME_ONLY = 'time_only';
    public const string FORMAT_TIME_SHORT = 'time_short';
    public const string FORMAT_RELATIVE = 'relative';
    public const string FORMAT_FULL_MICROSECONDS = 'full_microseconds';

    /**
     * Formats a raw date/time value according to a field display format token or PHP date pattern.
     *
     * @param mixed  $value   Raw database, string, timestamp, or DateTimeInterface value.
     * @param string $format  Display format token or PHP date format pattern.
     * @param string $locale  Target locale identifier.
     * @param bool   $wrapTag Whether to wrap relative output in an HTML <time> element.
     * @param (Closure(string, array<string, int|string>, string): string)|null $translate Optional domain translator.
     * @return string Formatted date/time string or empty string when blank.
     */
    public static function format(
        mixed $value,
        string $format = self::FORMAT_DATETIME_SECONDS,
        string $locale = 'en',
        bool $wrapTag = false,
        ?Closure $translate = null,
    ): string {
        if (LocalePluralAndDateFormatter::isZeroOrEmptyDate($value)) {
            return '';
        }

        $date = self::parse($value);
        if ($date === null) {
            return is_scalar($value) ? (string) $value : '';
        }

        return match ($format) {
            self::FORMAT_DATETIME_SECONDS => $date->format(self::SQL_DATETIME_FORMAT),
            self::FORMAT_DATETIME_SHORT => $date->format('Y-m-d H:i'),
            self::FORMAT_DATE_ONLY => $date->format('Y-m-d'),
            self::FORMAT_TIME_ONLY => $date->format('H:i:s'),
            self::FORMAT_TIME_SHORT => $date->format('H:i'),
            self::FORMAT_FULL_MICROSECONDS => $date->format('Y-m-d H:i:s.u'),
            self::FORMAT_RELATIVE, 'time_ago' => self::formatRelative($date, $locale, $wrapTag, $translate),
            default => $date->format($format),
        };
    }

    /**
     * Parses mixed raw values into a DateTimeImmutable instance via pure-Domain SSOT.
     */
    public static function parse(mixed $value): ?DateTimeImmutable
    {
        return LocalePluralAndDateFormatter::parseDateTime($value);
    }

    /**
     * Formats a DateTimeInterface into pure-Domain relative time with optional translator callback and `<time>` tag.
     *
     * @param (Closure(string, array<string, int|string>, string): string)|null $translate
     */
    public static function formatRelative(
        DateTimeInterface $date,
        string $locale = 'en',
        bool $wrapTag = false,
        ?Closure $translate = null,
        ?int $referenceTs = null,
    ): string {
        $cleanLocale = trim($locale) !== '' ? strtolower(trim($locale)) : 'en';
        $nowTs = $referenceTs ?? (new DateTimeImmutable())->getTimestamp();
        $diff = $nowTs - $date->getTimestamp();
        $isFuture = $diff < 0;
        $absDiff = abs($diff);

        [$key, $count, $fallback] = self::resolveRelativeDescriptor($absDiff, $isFuture);
        $text = $fallback;
        if ($translate !== null) {
            $translated = trim((string) $translate($key, ['count' => $count], $cleanLocale));
            if ($translated !== '' && $translated !== $key) {
                $text = strtr($translated, ['{count}' => (string) $count, '%count%' => (string) $count]);
            }
        }

        if (!$wrapTag) {
            return $text;
        }

        $iso = htmlspecialchars($date->format(self::SQL_DATETIME_FORMAT), ENT_QUOTES, 'UTF-8');

        return sprintf(
            '<time datetime="%s" title="%s">%s</time>',
            $iso,
            $iso,
            htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
        );
    }

    /**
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
     * @return array{0: string, 1: int, 2: string, 3: string, 4: bool}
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
