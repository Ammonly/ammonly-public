<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Domain\Contract;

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
     * Fetches current mid exchange rates against base currency (e.g. PLN).
     *
     * @return array{table: string, effective_date: string, rates: array<string, float>}
     */
    public function fetchExchangeRates(): array;
}
