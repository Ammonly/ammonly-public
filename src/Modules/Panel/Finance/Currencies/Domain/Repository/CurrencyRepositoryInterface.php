<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Currencies\Domain\Model\Currency;

/**
 * Currency Repository Contract (`#87 Currencies`).
 */
interface CurrencyRepositoryInterface
{
    /**
     * @return list<Currency>
     */
    public function findAll(): array;

    /**
     * @return list<Currency>
     */
    public function findActive(): array;

    public function findByCode(string $code): ?Currency;

    public function findById(int $id): ?Currency;

    public function save(Currency $currency): void;

    /**
     * Updates exchange rate and rate table metadata for a non-base currency by code.
     */
    public function updateRate(string $code, float $exchangeRate, ?string $tableNo, ?string $effectiveDate): void;

    /**
     * Marks the given currency as the tier's default/base currency (`is_base = 1`, `exchange_rate = 1.0`),
     * atomically rebasing all other currencies on the tier and syncing `default_currency` in settings.
     */
    public function setBaseCurrency(string $code): ?Currency;

    /**
     * Updates the `is_active` state of a non-base currency by 3-letter ISO code.
     */
    public function updateStatus(string $code, bool $isActive): ?Currency;

    /**
     * Deletes non-base currency by ID. Returns true on success, false if base or not found.
     */
    public function delete(int $id): bool;

    /**
     * Deletes non-base currency by 3-letter code. Returns true on success, false if base or not found.
     */
    public function deleteByCode(string $code): bool;

    /**
     * Records exchange rate snapshot into rate history table.
     */
    public function recordRateHistory(
        string $code,
        float $exchangeRate,
        string $tableNo,
        string $effectiveDate,
        string $source = 'MANUAL'
    ): void;

    /**
     * Retrieves historical exchange rates for specific currency.
     *
     * @return list<array<string, mixed>>
     */
    public function getRateHistory(string $code, int $limit = 30): array;

    /**
     * Retrieves all historical exchange rate entries ordered by effective date desc.
     *
     * @return list<array<string, mixed>>
     */
    public function getAllRateHistory(int $limit = 50): array;
}
