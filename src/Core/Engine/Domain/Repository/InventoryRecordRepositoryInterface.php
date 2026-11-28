<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for reading and saving inventory line items in dynamic inventory tables.
 */
interface InventoryRecordRepositoryInterface
{
    /**
     * Finds all line items for a specific parent record.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findItems(string $inventoryTable, int $recordId): array;

    /**
     * Replaces or saves line items for a parent record.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function saveItems(string $inventoryTable, int $recordId, array $items, int $owner = 1): void;

    /**
     * Deletes a single line item by ID (optionally scoped to a parent record ID).
     */
    public function deleteItem(string $inventoryTable, int $itemId, ?int $recordId = null): bool;
}
