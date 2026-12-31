<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ValidationException;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\WarehouseDocumentModule;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\WarehouseDocumentStatus;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Repository\WarehouseStockRepositoryInterface;
use App\Modules\Workspace\Logistics\Warehouses\Domain\ValueObject\StockItemDelta;

/**
 * Central transactional stock posting engine for all seven warehouse document modules.
 *
 * Projects O(k) status-transition deltas onto per-warehouse and global catalog balances,
 * enforces `allow_negative_stock = 0` strictly on active stock transitions, and records immutable ledger rows.
 */
final readonly class StockPostingEngine
{
    public function __construct(
        private WarehouseStockRepositoryInterface $repository,
    ) {
    }

    /**
     * Validates pre-persist document invariants (`before_create`, `before_update`, `before_delete`).
     *
     * @param array<string, mixed>      $payload
     * @param array<string, mixed>|null $snapshot
     */
    public function assertPrePersistInvariants(
        WarehouseDocumentModule $docModule,
        string $phase,
        array $payload,
        ?array $snapshot,
    ): void {
        if ($phase === 'before_delete') {
            $curStatus = strtolower(trim((string) ($snapshot['document_status'] ?? 'draft')));
            if (WarehouseDocumentStatus::blocksDeletionOrArchive($curStatus)) {
                throw new ValidationException([
                    'document_status' => 'Reserved or accepted warehouse documents must be cancelled before deletion.',
                ]);
            }

            return;
        }

        $merged = $snapshot !== null ? array_merge($snapshot, $payload) : $payload;
        $this->assertDistinctTransferWarehouses($docModule, $merged);

        if ($snapshot === null) {
            return;
        }
        $this->assertValidUpdateTransition($payload, $snapshot);
    }

    /**
     * Executes atomic delta projection after document header and line items have been persisted in the transaction.
     *
     * @param array{
     *     module_table: string,
     *     record_id: int,
     *     warehouse_id: int,
     *     document_number: string,
     *     from_status: string,
     *     to_status: string,
     *     actor_user_id: int
     * } $context
     */
    public function postStatusTransition(WarehouseDocumentModule $docModule, array $context): void
    {
        $fromStatus = strtolower(trim($context['from_status']));
        $toStatus = strtolower(trim($context['to_status']));
        if (!WarehouseDocumentStatus::isTransitionAllowed($fromStatus, $toStatus)) {
            throw new ValidationException([
                'document_status' => sprintf(
                    'Status transition from "%s" to "%s" is not permitted.',
                    $fromStatus,
                    $toStatus
                ),
            ]);
        }

        $dTotal = WarehouseDocumentStatus::stockWeight($toStatus)
            - WarehouseDocumentStatus::stockWeight($fromStatus);
        $dAcc = WarehouseDocumentStatus::acceptedWeight($toStatus)
            - WarehouseDocumentStatus::acceptedWeight($fromStatus);
        $dRes = WarehouseDocumentStatus::reservedWeight($toStatus)
            - WarehouseDocumentStatus::reservedWeight($fromStatus);
        if ($dTotal === 0 && $dAcc === 0 && $dRes === 0) {
            return;
        }

        $this->assertWarehouseReadyForMovement($context['warehouse_id']);
        $lines = $this->repository->findDocumentLines($context['module_table'], $context['record_id']);
        $built = StockItemDelta::buildSortedTransitionDeltas(
            $lines,
            $docModule->direction(),
            $fromStatus,
            $toStatus
        );
        if ($built['errors'] !== []) {
            throw new ValidationException($built['errors']);
        }

        $violations = $this->repository->applySortedDeltas([
            'warehouse_id'    => $context['warehouse_id'],
            'document_module' => $docModule->value,
            'document_id'     => $context['record_id'],
            'document_number' => $context['document_number'],
            'direction'       => $docModule->direction(),
            'from_status'     => $fromStatus,
            'to_status'       => $toStatus,
            'actor_user_id'   => $context['actor_user_id'],
        ], $built['deltas']);

        if ($violations !== []) {
            throw new ValidationException(['document_status' => implode(' ', $violations)]);
        }
    }

    private function assertWarehouseReadyForMovement(int $warehouseId): void
    {
        $wh = $this->repository->findWarehouseRow($warehouseId);
        if ($wh === null || (int) ($wh['special_access'] ?? 0) !== 1) {
            throw new ValidationException([
                'warehouse_id' => 'Selected warehouse does not exist or is unavailable.',
            ]);
        }
        $whStatus = strtolower(trim((string) ($wh['warehouse_status'] ?? 'active')));
        if ($whStatus !== 'active') {
            throw new ValidationException([
                'warehouse_id' => sprintf(
                    'Warehouse "%s" is currently not active (%s).',
                    (string) $wh['name'],
                    $whStatus
                ),
            ]);
        }
    }

    /** @param array<string, mixed> $merged */
    private function assertDistinctTransferWarehouses(WarehouseDocumentModule $docModule, array $merged): void
    {
        $whId = (int) ($merged['warehouse_id'] ?? 0);
        if ($docModule === WarehouseDocumentModule::WarehouseTransfersOut) {
            $targetId = (int) ($merged['target_warehouse_id'] ?? 0);
            if ($whId > 0 && $targetId > 0 && $whId === $targetId) {
                throw new ValidationException([
                    'target_warehouse_id' => 'Target warehouse must be different from the issuing warehouse.',
                ]);
            }
        } elseif ($docModule === WarehouseDocumentModule::WarehouseTransfersIn) {
            $sourceId = (int) ($merged['source_warehouse_id'] ?? 0);
            if ($whId > 0 && $sourceId > 0 && $whId === $sourceId) {
                throw new ValidationException([
                    'source_warehouse_id' => 'Source warehouse must be different from the receiving warehouse.',
                ]);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $snapshot
     */
    private function assertValidUpdateTransition(array $payload, array $snapshot): void
    {
        $rawOld = (string) ($snapshot['document_status_raw'] ?? $snapshot['document_status'] ?? 'draft');
        $oldStatus = strtolower(trim($rawOld));
        $newStatus = array_key_exists('document_status', $payload)
            ? strtolower(trim((string) $payload['document_status']))
            : $oldStatus;

        if (!WarehouseDocumentStatus::isTransitionAllowed($oldStatus, $newStatus)) {
            throw new ValidationException([
                'document_status' => sprintf(
                    'Status transition from "%s" to "%s" is not permitted.',
                    $oldStatus,
                    $newStatus
                ),
            ]);
        }
        if (
            array_key_exists('warehouse_id', $payload)
            && (int) $payload['warehouse_id'] !== (int) ($snapshot['warehouse_id'] ?? 0)
            && WarehouseDocumentStatus::blocksDeletionOrArchive($oldStatus)
        ) {
            throw new ValidationException([
                'warehouse_id' => 'Warehouse cannot be changed while the document is reserved or accepted.',
            ]);
        }
        if (
            array_key_exists('special_access', $payload)
            && (int) $payload['special_access'] !== 1
            && WarehouseDocumentStatus::blocksDeletionOrArchive($newStatus)
        ) {
            throw new ValidationException([
                'special_access' => 'Reserved or accepted documents must be cancelled before archiving or deleting.',
            ]);
        }
    }
}
