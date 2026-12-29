<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for exchange rates providers (e.g. National Bank of Poland NBP).
 */
interface ExchangeRatesProviderInterface
{
    /**
     * Unique driver machine name matching registered integrations driver.
     */
    public function getDriver(): string;

    /**
     * Fetches mid exchange rates against the provider's quote currency (e.g. PLN for NBP, EUR for ECB).
     *
     * When `$beforeDate` (`YYYY-MM-DD`) is provided, resolves the last published business-day table strictly
     * preceding `$beforeDate`.
     *
     * @return array{
     *     table: string,
     *     effective_date: string,
     *     rates: array<string, float>,
     *     rates_decimal?: array<string, string>
     * }
     */
    public function fetchExchangeRates(?string $beforeDate = null): array;
}
