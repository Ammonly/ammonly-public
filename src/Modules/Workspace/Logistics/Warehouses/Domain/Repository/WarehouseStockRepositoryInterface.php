<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Logistics\Warehouses\Domain\ValueObject\StockItemDelta;

/**
 * Transactional write-side contract for warehouse balance mutations, negative-stock guards, and ledger posting.
 */
interface WarehouseStockRepositoryInterface
{
    /** @return array<string, mixed>|null */
    public function findWarehouseRow(int $warehouseId): ?array;

    /** @return list<array<string, mixed>> */
    public function findDocumentLines(string $moduleTableName, int $documentId): array;

    /**
     * Atomically locks catalog + warehouse stock rows in sorted order, enforces `allow_negative_stock = 0`,
     * updates warehouse and global balances, writes append-only ledger rows, and queues CMS outbox updates.
     *
     * @param array{
     *     warehouse_id: int,
     *     document_module: string,
     *     document_id: int,
     *     document_number: string,
     *     direction: int,
     *     from_status: string,
     *     to_status: string,
     *     actor_user_id: int
     * } $postingMeta
     * @param list<StockItemDelta> $sortedDeltas
     * @return list<string> Negative-stock or missing-item error messages (empty when applied cleanly).
     */
    public function applySortedDeltas(array $postingMeta, array $sortedDeltas): array;
}
