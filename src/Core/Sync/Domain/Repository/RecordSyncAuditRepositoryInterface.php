<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for live record synchronization audit and sub-entity toggle control.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface RecordSyncAuditRepositoryInterface
{
    /**
     * Reads `is_sync_enabled` flag for a record, falling back to `$default` when column/row is absent.
     */
    public function fetchRecordSyncEnabledFlag(string $table, int $recordId, bool $default): bool;

    /**
     * Updates `is_sync_enabled` flag on a module record.
     */
    public function updateRecordSyncEnabledFlag(string $table, int $recordId, bool $enabled): void;

    /**
     * Fetches a single record row with explicit schema columns by primary key.
     *
     * @return array<string, mixed>|null
     */
    public function fetchTableRow(string $table, int $id): ?array;

    /**
     * Returns physical column names for the given table.
     *
     * @return list<string>
     */
    public function getTableColumns(string $table): array;

    /**
     * Inserts or updates a target tier record during direct toggle replication.
     *
     * @param array<string, mixed> $payload
     * @return array{target_id: int, operation: string}
     */
    public function upsertTargetRecord(string $table, int $existingTargetId, array $payload): array;

    /**
     * Appends an audit entry into `p_mod_sync_monitor_records`.
     */
    public function recordMonitorAudit(
        string $srcTier,
        string $dstTier,
        string $moduleName,
        int $srcId,
        int $dstId,
        string $op
    ): void;

    /**
     * Fetches sub-entity rows (`comments`, `documents`, `emails`) linked to a ticket.
     *
     * @param array<string, array<string, mixed>> $mapLookup
     * @return list<array<string, mixed>>
     */
    public function fetchSubModuleRows(
        string $table,
        string $moduleName,
        int $ticketId,
        string $labelCol,
        array $mapLookup,
        bool $defaultSync
    ): array;

    /**
     * Fetches chronological synchronization monitor rows for a record and its mapped counterpart.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchChronologicalAuditTrail(string $moduleName, int $recordId, int $targetId): array;
}
