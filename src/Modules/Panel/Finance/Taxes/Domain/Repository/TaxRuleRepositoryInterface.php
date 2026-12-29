<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRule;

/**
 * Repository interface for managing TaxRule models.
 */
interface TaxRuleRepositoryInterface
{
    /**
     * Find TaxRule by primary key ID.
     */
    public function findById(int $id): ?TaxRule;

    /**
     * List all active determination rules sorted by priority.
     *
     * @return TaxRule[]
     */
    public function findAllActive(): array;

    /**
     * List all tax rules matching optional filters.
     *
     * @param array<string, mixed> $filters
     * @return TaxRule[]
     */
    public function findAll(array $filters = []): array;

    /**
     * Save (insert or update) a TaxRule.
     */
    public function save(TaxRule $taxRule): TaxRule;

    /**
     * Delete TaxRule by ID.
     */
    public function delete(int $id): bool;
}
