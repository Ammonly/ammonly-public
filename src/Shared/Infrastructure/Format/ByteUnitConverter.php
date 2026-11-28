<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Format;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Utility for parsing human-readable memory/byte units into integer bytes.
 *
 * @package App\Shared\Infrastructure\Format
 */
final class ByteUnitConverter
{
    /**
     * Parses byte unit strings (e.g. '128M', '2G', '512K') into integer bytes.
     *
     * @param string $val Human-readable byte representation.
     * @return int Value in bytes or -1 if empty/disabled.
     */
    public static function parseBytes(string $val): int
    {
        $val = trim($val);
        if ($val === '' || $val === '-1') {
            return -1;
        }

        $last = strtolower($val[strlen($val) - 1]);
        $num = (int) $val;

        return match ($last) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => $num,
        };
    }
}
