<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Enumeration representing tax calculation and rounding level.
 */
enum RoundingStrategy: string
{
    case LINE_LEVEL = 'line_level';
    case HEADER_LEVEL = 'header_level';

    /**
     * Get human-readable description for rounding strategy.
     */
    public function label(): string
    {
        return match ($this) {
            self::LINE_LEVEL => 'Line Level (Round each row)',
            self::HEADER_LEVEL => 'Header Level (Sum bases, then round per rate)',
        };
    }
}
