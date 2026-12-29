<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;

/**
 * Repository interface for managing TaxRate domain aggregates.
 */
interface TaxRateRepositoryInterface
{
    /**
     * Find TaxRate by primary key ID.
     */
    public function findById(int $id): ?TaxRate;

    /**
     * Find TaxRate by unique tax code.
     */
    public function findByCode(string $code): ?TaxRate;

    /**
     * Get default active tax rate for the system.
     */
    public function findDefault(): ?TaxRate;

    /**
     * List all tax rates matching optional filters.
     *
     * @param array<string, mixed> $filters
     * @return TaxRate[]
     */
    public function findAll(array $filters = []): array;

    /**
     * Save (insert or update) a TaxRate aggregate.
     */
    public function save(TaxRate $taxRate): TaxRate;

    /**
     * Delete or soft-delete a TaxRate by ID.
     */
    public function delete(int $id): bool;
}
