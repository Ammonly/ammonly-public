<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Currencies\Domain\Model\Currency;

/**
 * Currency Repository Contract.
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
     * Updates exchange rate and NBP metadata for currency by code.
     */
    public function updateRate(string $code, float $exchangeRate, ?string $tableNo, ?string $effectiveDate): void;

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
        string $source = 'NBP'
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
