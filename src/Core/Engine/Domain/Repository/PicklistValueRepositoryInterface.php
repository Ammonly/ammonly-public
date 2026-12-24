<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Contract for Picklist Values persistence.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface PicklistValueRepositoryInterface
{
    /**
     * Lists all values for a picklist.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listByPicklistId(int $picklistId): array;

    /**
     * Creates a new picklist value.
     *
     * @param array<string, mixed> $data
     * @return int Created record ID.
     */
    public function createValue(int $picklistId, array $data, int $userId): int;

    /**
     * Updates an existing picklist value.
     *
     * @param array<string, mixed> $data
     */
    public function updateValue(int $valueId, int $picklistId, array $data): bool;

    /**
     * Updates stage process metadata on a picklist value (allowed even on system stage picklists).
     *
     * @param array<string, mixed> $data
     */
    public function updateStageMetadata(int $valueId, int $picklistId, array $data): bool;

    /**
     * Finds a picklist value record by ID and picklist ID.
     *
     * @return array<string, mixed>|null
     */
    public function findValue(int $valueId, int $picklistId): ?array;

    /**
     * Finds value string code by ID and picklist ID.
     */
    public function getValueCode(int $valueId, int $picklistId): ?string;

    /**
     * Marks a picklist value as pending delete.
     */
    public function markPendingDelete(int $valueId, int $picklistId): bool;

    /**
     * Reorders picklist values.
     *
     * @param list<int|string> $orderIds
     */
    public function reorderValues(int $picklistId, array $orderIds): bool;

    /**
     * Resolves the canonical machine name of a picklist by ID (or empty string if unknown).
     */
    public function findPicklistName(int $picklistId): string;
}
