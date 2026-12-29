<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Discounts\Domain\Model\DiscountRate;

/**
 * Repository interface for managing DiscountRate domain aggregates.
 */
interface DiscountRepositoryInterface
{
    /**
     * Find DiscountRate by primary key ID.
     */
    public function findById(int $id): ?DiscountRate;

    /**
     * Find DiscountRate by unique discount code.
     */
    public function findByCode(string $code): ?DiscountRate;

    /**
     * Get default active discount rate for the system.
     */
    public function findDefault(): ?DiscountRate;

    /**
     * List all discount rates matching optional filters.
     *
     * @param array<string, mixed> $filters
     * @return DiscountRate[]
     */
    public function findAll(array $filters = []): array;

    /**
     * Save (insert or update) a DiscountRate aggregate.
     */
    public function save(DiscountRate $discount): DiscountRate;

    /**
     * Delete or soft-delete a DiscountRate by ID.
     */
    public function delete(int $id): bool;
}
