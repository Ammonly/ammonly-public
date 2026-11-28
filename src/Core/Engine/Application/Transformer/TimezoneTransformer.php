<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Transformer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeZone;

/**
 * Timezone UiType Transformer.
 *
 * Handles UiType: timezone.
 * Normalizes, validates and formats IANA timezone identifier strings.
 *
 * @package App\Core\Engine\Application\Transformer
 */
final class TimezoneTransformer extends AbstractStringTransformer
{
    /** @var string[] Supported UiType names. */
    private const array SUPPORTED = ['timezone'];

    /** Default fallback timezone. */
    public const string DEFAULT_TIMEZONE = 'Europe/Warsaw';

    /** {@inheritdoc} */
    public function supports(string $uitypeName): bool
    {
        return in_array($uitypeName, self::SUPPORTED, true);
    }

    /** @var array<string, bool>|null In-memory lookup map of valid IANA timezones. */
    private static ?array $validTimezones = null;

    /**
     * Validates and normalizes IANA timezone string.
     *
     * @param mixed $value Raw timezone identifier.
     * @return string Valid IANA timezone or default fallback.
     */
    public static function normalizeTimezone(mixed $value): string
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_TIMEZONE;
        }

        $tz = trim((string) $value);
        self::$validTimezones ??= array_fill_keys(DateTimeZone::listIdentifiers(), true);

        return isset(self::$validTimezones[$tz]) ? $tz : self::DEFAULT_TIMEZONE;
    }
}
