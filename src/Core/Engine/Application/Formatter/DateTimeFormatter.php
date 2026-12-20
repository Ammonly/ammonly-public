<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Formatter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\Support\FieldDateTimeFormatter;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Translation\Domain\Support\LocalePluralAndDateFormatter;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Universal Application Date and Time Formatter.
 *
 * Delegates pure parsing, zero-date checks, and relative-time bucket calculation to Domain helpers
 * while managing resettable request-scoped translator & default-locale bindings.
 *
 * @package App\Core\Engine\Application\Formatter
 */
final class DateTimeFormatter implements ResettableCacheInterface
{
    public const string DEFAULT_LOCALE = 'en';
    public const string SQL_DATETIME_FORMAT = LocalePluralAndDateFormatter::SQL_DATETIME_FORMAT;
    public const string FORMAT_DATETIME_SECONDS = FieldDateTimeFormatter::FORMAT_DATETIME_SECONDS;
    public const string FORMAT_DATETIME_SHORT = FieldDateTimeFormatter::FORMAT_DATETIME_SHORT;
    public const string FORMAT_DATE_ONLY = FieldDateTimeFormatter::FORMAT_DATE_ONLY;
    public const string FORMAT_TIME_ONLY = FieldDateTimeFormatter::FORMAT_TIME_ONLY;
    public const string FORMAT_TIME_SHORT = FieldDateTimeFormatter::FORMAT_TIME_SHORT;
    public const string FORMAT_RELATIVE = FieldDateTimeFormatter::FORMAT_RELATIVE;
    public const string FORMAT_FULL_MICROSECONDS = FieldDateTimeFormatter::FORMAT_FULL_MICROSECONDS;

    private const string LOCALE_PATTERN = '/^[a-z]{2}(?:[_-][a-z]{2})?$/iD';

    private static ?string $defaultLocale = null;

    /** @var (Closure(string, array<string, int|string>, string): string)|null */
    private static ?Closure $translator = null;

    public static function resetMemoryState(): void
    {
        self::$defaultLocale = null;
        self::$translator = null;
    }

    public static function setDefaultLocale(?string $locale): void
    {
        RuntimeMemoryRegistry::register(self::class);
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
        RuntimeMemoryRegistry::register(self::class);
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
        if (LocalePluralAndDateFormatter::isZeroOrEmptyDate($value)) {
            return '';
        }

        return FieldDateTimeFormatter::format(
            $value,
            $format,
            self::resolveActiveLocale($locale),
            $wrapTag,
            self::$translator
        );
    }

    /**
     * Parses various raw date representations into a DateTimeImmutable instance via Domain SSOT.
     */
    public static function parse(mixed $value): ?DateTimeImmutable
    {
        return LocalePluralAndDateFormatter::parseDateTime($value);
    }

    /**
     * Formats a datetime into locale-aware relative time via i18n keys with English fallback.
     *
     * @param (Closure(string, array<string, int|string>, string): string)|null $translator Optional override.
     */
    public static function formatRelative(
        DateTimeInterface $date,
        ?string $locale = null,
        bool $wrapTag = false,
        ?Closure $translator = null,
        ?int $referenceTs = null,
    ): string {
        return FieldDateTimeFormatter::formatRelative(
            $date,
            self::resolveActiveLocale($locale),
            $wrapTag,
            $translator ?? self::$translator,
            $referenceTs
        );
    }
}
