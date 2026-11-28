<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Pure domain date/time formatting helper for FieldMetadata display formats.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
final class FieldDateTimeFormatter
{
    public const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';
    public const string FORMAT_DATETIME_SECONDS = 'datetime_seconds';
    public const string FORMAT_DATETIME_SHORT = 'datetime_short';
    public const string FORMAT_DATE_ONLY = 'date_only';
    public const string FORMAT_TIME_ONLY = 'time_only';
    public const string FORMAT_TIME_SHORT = 'time_short';
    public const string FORMAT_RELATIVE = 'relative';
    public const string FORMAT_FULL_MICROSECONDS = 'full_microseconds';

    /** @var list<string> */
    private const array PARSE_FORMATS = [
        'Y-m-d H:i:s.u',
        self::SQL_DATETIME_FORMAT,
        'Y-m-d H:i',
        'Y-m-d',
    ];

    /**
     * Formats a raw date/time value according to a field display format token or PHP date pattern.
     *
     * @param mixed  $value   Raw database, string, timestamp, or DateTimeInterface value.
     * @param string $format  Display format token or PHP date format pattern.
     * @param string $locale  Target locale identifier.
     * @param bool   $wrapTag Whether to wrap relative output in an HTML <time> element.
     * @return string Formatted date/time string or empty string when blank.
     */
    public static function format(
        mixed  $value,
        string $format = self::FORMAT_DATETIME_SECONDS,
        string $locale = 'en',
        bool   $wrapTag = false,
    ): string {
        if ($value === null || $value === '' || $value === '0000-00-00 00:00:00' || $value === '0000-00-00') {
            return '';
        }

        $date = self::parse($value);
        if ($date === null) {
            return is_scalar($value) ? (string) $value : '';
        }

        return match ($format) {
            self::FORMAT_DATETIME_SECONDS  => $date->format(self::SQL_DATETIME_FORMAT),
            self::FORMAT_DATETIME_SHORT    => $date->format('Y-m-d H:i'),
            self::FORMAT_DATE_ONLY         => $date->format('Y-m-d'),
            self::FORMAT_TIME_ONLY         => $date->format('H:i:s'),
            self::FORMAT_TIME_SHORT        => $date->format('H:i'),
            self::FORMAT_FULL_MICROSECONDS => $date->format('Y-m-d H:i:s.u'),
            self::FORMAT_RELATIVE, 'time_ago' => self::formatRelative($date, $locale, $wrapTag),
            default                        => $date->format($format),
        };
    }

    /**
     * Parses mixed raw values into a DateTimeImmutable instance.
     */
    public static function parse(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        if (is_int($value) || (is_string($value) && ctype_digit(trim($value)) && (int) trim($value) > 0)) {
            return (new DateTimeImmutable())->setTimestamp((int) $value);
        }

        return is_scalar($value) ? self::parseFromString((string) $value) : null;
    }

    private static function parseFromString(string $raw): ?DateTimeImmutable
    {
        $str = trim($raw);
        if ($str === '' || $str === '0000-00-00 00:00:00' || $str === '0000-00-00') {
            return null;
        }

        $normalized = str_replace('T', ' ', $str);
        $result = null;
        foreach (self::PARSE_FORMATS as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $normalized);
            if ($dt !== false) {
                $result = $dt;
                break;
            }
        }

        if ($result === null) {
            $timestamp = strtotime($normalized);
            $result = $timestamp !== false ? (new DateTimeImmutable())->setTimestamp($timestamp) : null;
        }

        return $result;
    }

    private static function formatRelative(DateTimeInterface $date, string $locale, bool $wrapTag): string
    {
        $diff = (new DateTimeImmutable())->getTimestamp() - $date->getTimestamp();
        $isFuture = $diff < 0;
        $absDiff = abs($diff);
        $text = self::formatRelativeText($absDiff, $isFuture, $locale);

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

    private static function formatRelativeText(int $absDiff, bool $isFuture, string $locale): string
    {
        if ($absDiff < 45) {
            return $isFuture ? 'in a moment' : 'just now';
        }

        [$amount, $unit] = self::resolveRelativeUnit($absDiff, $locale);
        $spacing = $unit === 'm' ? '' : ' ';

        return $isFuture ? "in {$amount}{$spacing}{$unit}" : "{$amount}{$spacing}{$unit} ago";
    }

    /**
     * @return array{0: int, 1: string}
     */
    private static function resolveRelativeUnit(int $diff, string $locale): array
    {
        if ($diff < 3600) {
            $result = [max(1, (int) round($diff / 60)), $locale === 'pl' ? 'min' : 'm'];
        } elseif ($diff < 86400) {
            $hours = (int) round($diff / 3600);
            $result = [$hours, $hours === 1 ? 'hour' : 'hours'];
        } elseif ($diff < 2592000) {
            $days = (int) round($diff / 86400);
            $result = [$days, $days === 1 ? 'day' : 'days'];
        } elseif ($diff < 31536000) {
            $months = (int) round($diff / 2592000);
            $result = [$months, $months === 1 ? 'month' : 'months'];
        } else {
            $years = (int) round($diff / 31536000);
            $result = [$years, $years === 1 ? 'year' : 'years'];
        }

        return $result;
    }
}
