<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxGroup;

/**
 * Repository interface for managing TaxGroup aggregates.
 */
interface TaxGroupRepositoryInterface
{
    /**
     * Find TaxGroup by primary key ID.
     */
    public function findById(int $id): ?TaxGroup;

    /**
     * Find TaxGroup by unique group code.
     */
    public function findByCode(string $code): ?TaxGroup;

    /**
     * List all tax groups.
     *
     * @param array<string, mixed> $filters
     * @return TaxGroup[]
     */
    public function findAll(array $filters = []): array;

    /**
     * Save TaxGroup and its items.
     */
    public function save(TaxGroup $taxGroup): TaxGroup;

    /**
     * Delete TaxGroup by ID.
     */
    public function delete(int $id): bool;
}
