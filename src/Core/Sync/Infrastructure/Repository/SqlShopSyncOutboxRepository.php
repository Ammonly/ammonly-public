<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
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
    private const string TS_MICRO_FORMAT = 'Y-m-d H:i:s.u';
    private const string EXPLICIT_COLUMNS =
        '`id`, `entity_type`, `entity_id`, `operation`, `payload_hash`, `debounce_until`, '
        . '`status`, `attempts`, `locked_at`, `last_error`, `created_at`, `updated_at`';

    private ?bool $tableExistsCache = null;
    private ?bool $hasHubColumnsCache = null;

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

        $cleanType = trim($entityType);
        $canonicalModule = self::normalizeCanonicalModuleName($cleanType);
        $cleanOp = trim($operation) !== '' ? trim($operation) : 'update';
        $dueTs = time() + max(0, $debounceSeconds);
        $dueAt = gmdate(self::DATETIME_FORMAT, $dueTs);
        $isHubIdOnlyModule = in_array($canonicalModule, ['shop_newsletter', 'newsletter'], true);
        if ($isHubIdOnlyModule && $this->hasHubColumns()) {
            $availAt = gmdate(self::TS_MICRO_FORMAT, $dueTs);
            $sql = $this->isSqlite()
                ? "INSERT INTO `{$shopPrefix}core_sync_outbox`"
                    . ' (`event_uuid`, `module_name`, `record_id`, `entity_type`, `entity_id`, `operation`,'
                    . ' `payload_hash`, `debounce_until`, `available_at`, `status`, `attempts`,'
                    . ' `locked_at`, `claimed_at`, `acked_at`, `last_error`, `special_access`)'
                    . " VALUES (:uuid, :mod_name, :rec_id, :et, :eid, :op, :hash, :due, :avail, 'pending', 0,"
                    . ' NULL, NULL, NULL, NULL, 1)'
                    . ' ON CONFLICT(`entity_type`, `entity_id`, `operation`) DO UPDATE SET'
                    . ' `event_uuid` = excluded.`event_uuid`, `module_name` = excluded.`module_name`,'
                    . ' `record_id` = excluded.`record_id`, `payload_hash` = excluded.`payload_hash`,'
                    . ' `debounce_until` = excluded.`debounce_until`, `available_at` = excluded.`available_at`,'
                    . " `status` = 'pending', `attempts` = 0, `locked_at` = NULL,"
                    . ' `claimed_at` = NULL, `acked_at` = NULL, `last_error` = NULL, `special_access` = 1'
                : "INSERT INTO `{$shopPrefix}core_sync_outbox`"
                    . ' (`event_uuid`, `module_name`, `record_id`, `entity_type`, `entity_id`, `operation`,'
                    . ' `payload_hash`, `debounce_until`, `available_at`, `status`, `attempts`,'
                    . ' `locked_at`, `claimed_at`, `acked_at`, `last_error`, `special_access`)'
                    . " VALUES (:uuid, :mod_name, :rec_id, :et, :eid, :op, :hash, :due, :avail, 'pending', 0,"
                    . ' NULL, NULL, NULL, NULL, 1)'
                    . ' ON DUPLICATE KEY UPDATE'
                    . ' `event_uuid` = VALUES(`event_uuid`), `module_name` = VALUES(`module_name`),'
                    . ' `record_id` = VALUES(`record_id`), `payload_hash` = VALUES(`payload_hash`),'
                    . ' `debounce_until` = VALUES(`debounce_until`), `available_at` = VALUES(`available_at`),'
                    . " `status` = 'pending', `attempts` = 0, `locked_at` = NULL,"
                    . ' `claimed_at` = NULL, `acked_at` = NULL, `last_error` = NULL, `special_access` = 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':uuid'     => $this->generateUuidV4(),
                ':mod_name' => $canonicalModule,
                ':rec_id'   => $entityId,
                ':et'       => $cleanType,
                ':eid'      => $entityId,
                ':op'       => $cleanOp,
                ':hash'     => $payloadHash,
                ':due'      => $dueAt,
                ':avail'    => $availAt,
            ]);

            return;
        }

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
            ':et'   => $cleanType,
            ':eid'  => $entityId,
            ':op'   => $cleanOp,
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
        try {
            $rows = $this->fetchDueRows($now, $safeLimit);
            $this->lockClaimedRows($rows, $now);
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (\PDOException $exception) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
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

    private function hasHubColumns(): bool
    {
        if ($this->hasHubColumnsCache !== null) {
            return $this->hasHubColumnsCache;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::shop()->coreTable('sync_outbox'));

        return $this->hasHubColumnsCache = isset($cols['event_uuid'], $cols['module_name'], $cols['available_at']);
    }

    private function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    private function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    private static function normalizeCanonicalModuleName(string $entityType): string
    {
        return match (strtolower(trim($entityType))) {
            'shop_order'        => 'shop_orders',
            'shop_inquiry'      => 'shop_inquiries',
            'shop_form'         => 'shop_forms',
            'shop_quote'        => 'shop_quotes',
            'shop_ticket'       => 'shop_tickets',
            'shop_complaint'    => 'shop_complaints',
            'shop_return'       => 'shop_returns',
            'shop_cart'         => 'shop_carts',
            'shop_review'       => 'shop_reviews',
            default             => strtolower(trim($entityType)),
        };
    }
}
