<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Tier-local Outbox Repository (`{prefix}core_sync_outbox`) for One-Way Panel Hub Synchronization.
 *
 * Worker tiers (`helpdesk`, `crm`, `shop`) append local mutation events without holding
 * any outbound cross-tier credentials; `panel` pulls and acknowledges batches via `/api/v1/{tier}/system/sync/*`.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCoreSyncOutboxRepository
{
    private const int MAX_BATCH_LIMIT = 100;
    private const int MAX_ATTEMPTS = 5;
    private const int DEFAULT_LEASE_SECONDS = 300;
    private const int BASE_BACKOFF_SECONDS = 30;
    private const int MAX_BACKOFF_SECONDS = 3600;
    private const string TS_FORMAT = 'Y-m-d H:i:s.u';
    private string $tableName;

    public function __construct(
        private PDO $pdo,
        AppTier|string|null $tierOrPrefix = null,
    ) {
        $effective = $tierOrPrefix ?? AppTier::from('panel');
        $rawPrefix = $effective instanceof AppTier ? $effective->prefix() : $effective;
        $this->tableName = SqlIdentifierValidator::assertIdentifier($rawPrefix) . 'core_sync_outbox';
    }

    /**
     * Enqueues a tier-local record mutation unless executing inside a `SyncExecutionContext` loop guard.
     *
     * @param array<string, mixed> $payload
     */
    public function enqueue(
        string $moduleName,
        int $recordId,
        string $operation = 'upsert',
        array $payload = [],
        ?string $eventUuid = null,
    ): ?string {
        if (
            SyncExecutionContext::isOriginatingFromSync()
            || SyncExecutionContext::isSuppressed($moduleName, $recordId)
        ) {
            return null;
        }

        $uuid = $eventUuid !== null && trim($eventUuid) !== '' ? trim($eventUuid) : $this->generateUuidV4();
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', $json);
        $now = gmdate(self::TS_FORMAT);

        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->tableName}` "
            . '(`event_uuid`, `module_name`, `record_id`, `operation`, `payload_json`, `payload_hash`, '
            . '`status`, `attempts`, `available_at`, `special_access`, `created_at`) '
            . 'VALUES (:uuid, :mod, :rid, :op, :payload, :hash, :status, 0, :avail, 1, :created)'
        );
        $stmt->execute([
            ':uuid'    => $uuid,
            ':mod'     => $moduleName,
            ':rid'     => $recordId,
            ':op'      => $operation,
            ':payload' => $json,
            ':hash'    => $hash,
            ':status'  => 'pending',
            ':avail'   => $now,
            ':created' => $now,
        ]);

        return $uuid;
    }

    /**
     * Reclaims crashed `claimed` outbox rows whose lease expired back to `pending`.
     */
    public function reclaimStaleClaims(int $leaseSeconds = self::DEFAULT_LEASE_SECONDS): int
    {
        $cutoff = gmdate(self::TS_FORMAT, time() - max(1, $leaseSeconds));
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->tableName}` "
            . "SET `status` = 'pending', `claimed_at` = NULL "
            . "WHERE `special_access` = 1 AND `status` = 'claimed' "
            . 'AND `event_uuid` IS NOT NULL AND `claimed_at` IS NOT NULL AND `claimed_at` <= :cutoff'
        );
        $stmt->execute([':cutoff' => $cutoff]);

        return $stmt->rowCount();
    }

    /**
     * Atomically claims up to `100` pending outbox events for Panel ingestion.
     *
     * @return list<array<string, mixed>>
     */
    public function claimPendingBatch(int $limit = 50, int $staleLeaseSeconds = self::DEFAULT_LEASE_SECONDS): array
    {
        $safeLimit = max(1, min(self::MAX_BATCH_LIMIT, $limit));
        $now = gmdate(self::TS_FORMAT);
        $lockSuffix = $this->isMysqlDriver() ? ' FOR UPDATE SKIP LOCKED' : '';

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            if ($staleLeaseSeconds > 0) {
                $this->reclaimStaleClaims($staleLeaseSeconds);
            }

            $stmt = $this->pdo->prepare(
                'SELECT `id`, `event_uuid`, `module_name`, `record_id`, `operation`, `payload_json`, '
                . '`payload_hash`, `attempts` '
                . "FROM `{$this->tableName}` "
                . "WHERE `special_access` = 1 AND `status` = 'pending' "
                . 'AND `event_uuid` IS NOT NULL AND `available_at` <= :now '
                . "ORDER BY `available_at` ASC, `id` ASC LIMIT {$safeLimit}{$lockSuffix}"
            );
            $stmt->execute([':now' => $now]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            $claimStmt = $this->pdo->prepare(
                "UPDATE `{$this->tableName}` "
                . "SET `status` = 'claimed', `claimed_at` = :now "
                . "WHERE `id` = :id AND `status` = 'pending'"
            );
            $items = [];
            foreach ($rows as $row) {
                $id = (int) ($row['id'] ?? 0);
                $claimStmt->execute([':now' => $now, ':id' => $id]);
                if ($claimStmt->rowCount() !== 1) {
                    continue;
                }
                $decoded = json_decode((string) ($row['payload_json'] ?? '{}'), true);
                $items[] = [
                    'id'           => $id,
                    'event_uuid'   => (string) ($row['event_uuid'] ?? ''),
                    'module_name'  => (string) ($row['module_name'] ?? ''),
                    'record_id'    => (int) ($row['record_id'] ?? 0),
                    'operation'    => (string) ($row['operation'] ?? 'upsert'),
                    'payload'      => is_array($decoded) ? $decoded : [],
                    'payload_hash' => (string) ($row['payload_hash'] ?? ''),
                    'attempts'     => (int) ($row['attempts'] ?? 0),
                ];
            }

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $items;
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Acknowledges processed UUIDs and schedules retryable failures with exponential backoff.
     *
     * @param list<string>          $ackedUuids
     * @param array<string, string> $failedErrorsByUuid
     */
    public function acknowledge(array $ackedUuids, array $failedErrorsByUuid = []): int
    {
        $now = gmdate(self::TS_FORMAT);
        $updated = 0;

        if ($ackedUuids !== []) {
            $ackStmt = $this->pdo->prepare(
                "UPDATE `{$this->tableName}` "
                . "SET `status` = 'acked', `acked_at` = :now, `claimed_at` = NULL "
                . 'WHERE `event_uuid` = :uuid'
            );
            foreach ($ackedUuids as $uuid) {
                $trimmed = trim($uuid);
                if ($trimmed !== '') {
                    $ackStmt->execute([':now' => $now, ':uuid' => $trimmed]);
                    $updated += $ackStmt->rowCount();
                }
            }
        }

        if ($failedErrorsByUuid !== []) {
            $updated += $this->recordFailedEvents($failedErrorsByUuid);
        }

        return $updated;
    }

    /** @param array<string, string> $failedErrorsByUuid */
    private function recordFailedEvents(array $failedErrorsByUuid): int
    {
        $selectStmt = $this->pdo->prepare(
            "SELECT `attempts` FROM `{$this->tableName}` WHERE `event_uuid` = :uuid LIMIT 1"
        );
        $retryStmt = $this->pdo->prepare(
            "UPDATE `{$this->tableName}` "
            . "SET `status` = :status, `attempts` = :attempts, `last_error` = :err, "
            . '`available_at` = :avail, `claimed_at` = NULL '
            . 'WHERE `event_uuid` = :uuid'
        );

        $updated = 0;
        foreach ($failedErrorsByUuid as $uuid => $err) {
            $trimmed = trim($uuid);
            if ($trimmed === '') {
                continue;
            }
            $selectStmt->execute([':uuid' => $trimmed]);
            $current = $selectStmt->fetchColumn();
            $selectStmt->closeCursor();
            if ($current === false) {
                continue;
            }

            $nextAttempts = ((int) $current) + 1;
            $exhausted = $nextAttempts >= self::MAX_ATTEMPTS;
            $backoffSeconds = min(
                self::MAX_BACKOFF_SECONDS,
                self::BASE_BACKOFF_SECONDS * (2 ** max(0, $nextAttempts - 1))
            );
            $nextAvailable = gmdate(self::TS_FORMAT, time() + ($exhausted ? 0 : $backoffSeconds));

            $retryStmt->execute([
                ':status'   => $exhausted ? 'failed' : 'pending',
                ':attempts' => $nextAttempts,
                ':err'      => mb_substr($err, 0, 500),
                ':avail'    => $nextAvailable,
                ':uuid'     => $trimmed,
            ]);
            $updated += $retryStmt->rowCount();
        }

        return $updated;
    }

    private function isMysqlDriver(): bool
    {
        return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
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
}
