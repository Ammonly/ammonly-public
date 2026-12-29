<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for tier-scoped Tax Engine settings (`tax_*` keys in `core_settings_records`).
 */
interface TaxSettingsRepositoryInterface
{
    /**
     * @return array{
     *     default_price_mode: string,
     *     wht_enabled: bool,
     *     rounding_strategy: string,
     *     math_rounding_mode: string
     * }
     */
    public function loadSettings(): array;

    /**
     * @param array{
     *     default_price_mode: string,
     *     wht_enabled: bool,
     *     rounding_strategy: string,
     *     math_rounding_mode: string
     * } $settings
     */
    public function saveSettings(array $settings): bool;
}
