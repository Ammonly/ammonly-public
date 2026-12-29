<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for currency exchange rates synchronization services.
 */
interface CurrencySyncServiceInterface
{
    /**
     * Synchronizes current exchange rates with external provider.
     *
     * @return array{
     *     table: string,
     *     effective_date: string,
     *     updated_count: int,
     *     updated_codes: list<string>
     * }
     */
    public function syncRates(): array;
}
