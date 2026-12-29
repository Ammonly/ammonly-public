<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enumeration representing the mathematical rounding method.
 */
enum RoundingMethod: string
{
    case HALF_UP = 'half_up';
    case HALF_EVEN = 'half_even';

    /**
     * Round a float value according to the configured rounding method and precision.
     */
    public function round(float $value, int $precision = 2): float
    {
        $mode = match ($this) {
            self::HALF_UP => PHP_ROUND_HALF_UP,
            self::HALF_EVEN => PHP_ROUND_HALF_EVEN,
        };

        return round($value, $precision, $mode);
    }
}
