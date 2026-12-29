<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Format\Domain\Model\UserNumberFormatSettings;

/**
 * Domain Service Contract for formatting numeric, monetary and percentage values.
 *
 * @package App\Core\Format\Domain\Service
 */
interface NumberFormatterInterface
{
    /**
     * Formats a numeric value with specified decimal places and user regional separators.
     *
     * @param float|int|string|null $value Raw numeric value.
     * @param int|null $decimals Number of decimal places (null for default/inferred).
     * @param UserNumberFormatSettings|null $settings Optional explicit formatting settings.
     * @return string Formatted number string.
     */
    public function formatNumber(
        float|int|string|null $value,
        ?int $decimals = null,
        ?UserNumberFormatSettings $settings = null
    ): string;

    /**
     * Formats a monetary amount according to regional placement, symbol/code and separators.
     *
     * @param float|int|string|null $value Raw monetary amount.
     * @param string $currency Currency ISO code (empty string formats amount without currency label).
     * @param int|null $decimals Optional precision override.
     * @param UserNumberFormatSettings|null $settings Optional explicit formatting settings.
     * @return string Formatted currency string.
     */
    public function formatCurrency(
        float|int|string|null $value,
        string $currency = '',
        ?int $decimals = null,
        ?UserNumberFormatSettings $settings = null
    ): string;

    /**
     * Formats an integer value with user thousands separators.
     *
     * @param int|string|null $value Raw integer value.
     * @param UserNumberFormatSettings|null $settings Optional explicit formatting settings.
     * @return string Formatted integer string.
     */
    public function formatInteger(
        int|string|null $value,
        ?UserNumberFormatSettings $settings = null
    ): string;

    /**
     * Formats a percentage value.
     *
     * @param float|int|string|null $value Raw percentage value (e.g. 23.5 for 23.5%).
     * @param int $decimals Decimal places.
     * @param UserNumberFormatSettings|null $settings Optional explicit formatting settings.
     * @return string Formatted percentage string.
     */
    public function formatPercent(
        float|int|string|null $value,
        int $decimals = 2,
        ?UserNumberFormatSettings $settings = null
    ): string;
}
