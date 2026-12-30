<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Utils;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Central scalar normalization, boolean parsing, email masking, and byte formatting helpers.
 *
 * @package App\Shared\Utils
 */
final readonly class ScalarNormalizer
{
    private const int BYTES_PER_MIB = 1_048_576;
    private const int BYTES_PER_GIB = 1_073_741_824;
    private const array TRUTHY_STRINGS = ['1', 'true', 'yes', 'on'];
    private const array FALSY_STRINGS = ['0', 'false', 'no', 'off'];

    /**
     * Parses a scalar value as a boolean, matching canonical truthy tokens (`1`, `true`, `yes`, `on`).
     */
    public static function toBool(mixed $value, bool $default = false): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value), is_float($value) => (int) $value === 1,
            is_string($value) && trim($value) !== '' => in_array(
                strtolower(trim($value)),
                self::TRUTHY_STRINGS,
                true
            ),
            default => $default,
        };
    }

    /**
     * Strictly parses a boolean value, returning `null` for unrecognized or empty inputs.
     */
    public static function tryToBool(mixed $value): ?bool
    {
        $normalized = is_string($value) ? strtolower(trim($value)) : null;

        return match (true) {
            is_bool($value) => $value,
            is_int($value), is_float($value) => match ((int) $value) {
                1 => true,
                0 => false,
                default => null,
            },
            $normalized !== null && in_array($normalized, self::TRUTHY_STRINGS, true) => true,
            $normalized !== null && in_array($normalized, self::FALSY_STRINGS, true) => false,
            default => null,
        };
    }

    /**
     * Redacts the local part of an email address for safe audit logging.
     */
    public static function maskEmail(string $email): string
    {
        $parts = explode('@', strtolower(trim($email)), 2);

        return count($parts) === 2
            ? substr($parts[0], 0, min(2, strlen($parts[0]))) . '***@' . $parts[1]
            : '***';
    }

    /**
     * Formats byte counts using binary IEC units (`MiB` / `GiB`).
     */
    public static function formatBinaryBytes(int $bytes, bool $allowGib = true): string
    {
        if ($allowGib && $bytes >= self::BYTES_PER_GIB) {
            return round($bytes / self::BYTES_PER_GIB, 1) . ' GiB';
        }

        return round($bytes / self::BYTES_PER_MIB, 1) . ' MiB';
    }
}
