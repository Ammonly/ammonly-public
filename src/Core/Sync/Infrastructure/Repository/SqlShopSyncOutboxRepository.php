<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\ShopSyncOutboxRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * SQL implementation for the Shop Tier transactional outbox (`s_core_sync_outbox`).
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class SqlShopSyncOutboxRepository implements ShopSyncOutboxRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string EXPLICIT_COLUMNS =
        '`id`, `entity_type`, `entity_id`, `operation`, `payload_hash`, `debounce_until`, '
        . '`status`, `attempts`, `locked_at`, `last_error`, `created_at`, `updated_at`';

    private ?bool $tableExistsCache = null;

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    public function hasOutboxTable(): bool
    {
        if ($this->tableExistsCache !== null) {
            return $this->tableExistsCache;
        }
        $sql = $this->isSqlite()
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':t' => AppTier::shop()->coreTable('sync_outbox')]);

        return $this->tableExistsCache = ($stmt->fetchColumn() !== false);
    }

    public function upsertEvent(
        string $entityType,
        int $entityId,
        string $operation = 'update',
        ?string $payloadHash = null,
        int $debounceSeconds = 0
    ): void {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->hasOutboxTable() || $entityId <= 0 || trim($entityType) === '') {
            return;
        }

        $dueAt = gmdate(self::DATETIME_FORMAT, time() + max(0, $debounceSeconds));
        $sql = $this->isSqlite()
            ? "INSERT INTO `{$shopPrefix}core_sync_outbox`"
                . ' (`entity_type`, `entity_id`, `operation`, `payload_hash`, `debounce_until`,'
                . ' `status`, `attempts`, `locked_at`, `last_error`)'
                . " VALUES (:et, :eid, :op, :hash, :due, 'pending', 0, NULL, NULL)"
                . ' ON CONFLICT(`entity_type`, `entity_id`, `operation`) DO UPDATE SET'
                . ' `payload_hash` = excluded.`payload_hash`, `debounce_until` = excluded.`debounce_until`,'
                . " `status` = 'pending', `attempts` = 0, `locked_at` = NULL, `last_error` = NULL"
            : "INSERT INTO `{$shopPrefix}core_sync_outbox`"
                . ' (`entity_type`, `entity_id`, `operation`, `payload_hash`, `debounce_until`,'
                . ' `status`, `attempts`, `locked_at`, `last_error`)'
                . " VALUES (:et, :eid, :op, :hash, :due, 'pending', 0, NULL, NULL)"
                . ' ON DUPLICATE KEY UPDATE'
                . ' `payload_hash` = VALUES(`payload_hash`), `debounce_until` = VALUES(`debounce_until`),'
                . " `status` = 'pending', `attempts` = 0, `locked_at` = NULL, `last_error` = NULL";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':et'   => trim($entityType),
            ':eid'  => $entityId,
            ':op'   => trim($operation) !== '' ? trim($operation) : 'update',
            ':hash' => $payloadHash,
            ':due'  => $dueAt,
        ]);
    }

    public function reclaimStaleLocks(int $staleSeconds = 300): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->hasOutboxTable()) {
            return 0;
        }
        $cutoff = gmdate(self::DATETIME_FORMAT, time() - max(1, $staleSeconds));
        $stmt = $this->pdo->prepare(
            "UPDATE `{$shopPrefix}core_sync_outbox` SET `status` = 'pending', `locked_at` = NULL"
            . " WHERE `status` = 'processing' AND `locked_at` IS NOT NULL AND `locked_at` <= :cutoff"
        );
        $stmt->execute([':cutoff' => $cutoff]);

        return $stmt->rowCount();
    }

    /** @return list<array<string, mixed>> */
    public function claimDueBatch(int $limit = 50): array
    {
        if (!$this->hasOutboxTable()) {
            return [];
        }
        $safeLimit = max(1, min($limit, 500));
        $now = gmdate(self::DATETIME_FORMAT);
        $startedTx = $this->beginClaimTransaction();
        $rows = $this->fetchDueRows($now, $safeLimit);
        $this->lockClaimedRows($rows, $now);
        if ($startedTx && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }

        return $rows;
    }

    public function markCompleted(int $id): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->hasOutboxTable() || $id <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `{$shopPrefix}core_sync_outbox` SET `status` = 'completed', `locked_at` = NULL, `last_error` = NULL"
            . ' WHERE `id` = :id'
        );
        $stmt->execute([':id' => $id]);
    }

    public function markRetryOrFailed(int $id, string $errorMessage, int $backoffSeconds, bool $exhausted): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->hasOutboxTable() || $id <= 0) {
            return;
        }
        $nextStatus = $exhausted ? 'failed' : 'pending';
        $nextDue = gmdate(self::DATETIME_FORMAT, time() + max(5, $backoffSeconds));
        $stmt = $this->pdo->prepare(
            "UPDATE `{$shopPrefix}core_sync_outbox`"
            . ' SET `status` = :st, `attempts` = `attempts` + 1, `debounce_until` = :due,'
            . ' `locked_at` = NULL, `last_error` = :err'
            . ' WHERE `id` = :id'
        );
        $stmt->execute([
            ':st'  => $nextStatus,
            ':due' => $nextDue,
            ':err' => substr($errorMessage, 0, 1000),
            ':id'  => $id,
        ]);
    }

    private function beginClaimTransaction(): bool
    {
        if ($this->pdo->inTransaction()) {
            return false;
        }

        return $this->pdo->beginTransaction();
    }

    /** @return list<array<string, mixed>> */
    private function fetchDueRows(string $now, int $limit): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $lockClause = $this->isSqlite() ? '' : ' FOR UPDATE SKIP LOCKED';
        $sql = 'SELECT ' . self::EXPLICIT_COLUMNS . " FROM `{$shopPrefix}core_sync_outbox`"
            . " WHERE `status` = 'pending' AND `entity_type` IS NOT NULL AND `debounce_until` <= :now"
            . " ORDER BY `debounce_until` ASC, `id` ASC LIMIT {$limit}{$lockClause}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':now' => $now]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<array<string, mixed>> $rows */
    private function lockClaimedRows(array $rows, string $now): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        $ids = array_values(array_filter(array_map(static fn(array $r): int => (int) ($r['id'] ?? 0), $rows)));
        if ($ids === []) {
            return;
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "UPDATE `{$shopPrefix}core_sync_outbox` SET `status` = 'processing', `locked_at` = ? "
                . "WHERE `id` IN ({$placeholders})"
        );
        $stmt->execute(array_merge([$now], $ids));
    }

    private function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }
}
