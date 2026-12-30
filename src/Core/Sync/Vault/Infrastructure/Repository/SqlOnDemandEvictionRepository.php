<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * SQL Data-Access Helper for `PostSyncEvictionService` on `On-Demand` Tiers.
 *
 * Evaluates reference-counted hydration lease holds, unacknowledged outbox holds, unsettled
 * payment-webhook order PII scrubbing, and foreign-key safety checks prior to physical row eviction.
 *
 * @package App\Core\Sync\Vault\Infrastructure\Repository
 */
final readonly class SqlOnDemandEvictionRepository
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    /**
     * @param list<string> $uuids
     * @return list<array{module: string, record_id: int}>
     */
    public function loadAckedOutboxTargets(string $outboxTable, array $uuids): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $outboxTable);
        if (!isset($cols['event_uuid'])) {
            return [];
        }
        $quoted = SqlIdentifierValidator::quote($outboxTable);
        $ph = implode(', ', array_fill(0, count($uuids), '?'));
        $entCols = isset($cols['entity_type'], $cols['entity_id']) ? ', `entity_type`, `entity_id`' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `module_name`, `record_id`{$entCols} FROM {$quoted} WHERE `event_uuid` IN ({$ph})"
        );
        $stmt->execute($uuids);

        $targets = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $mod = trim((string) (($row['module_name'] ?? '') ?: ($row['entity_type'] ?? '')));
            $rid = max((int) ($row['record_id'] ?? 0), (int) ($row['entity_id'] ?? 0));
            if ($mod !== '' && $rid > 0) {
                $targets[] = ['module' => $mod, 'record_id' => $rid];
            }
        }

        return $targets;
    }

    /** @return array{module: string, record_id: int}|null */
    public function findOutboxTargetByJobId(string $outboxTable, int $jobId, bool $scrubPayload): ?array
    {
        $quotedOutbox = SqlIdentifierValidator::quote($outboxTable);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $outboxTable);
        $modExpr = isset($cols['module_name']) ? '`module_name`' : "'' AS `module_name`";
        $recExpr = isset($cols['record_id']) ? '`record_id`' : '0 AS `record_id`';
        $entExpr = isset($cols['entity_type']) ? '`entity_type`' : "'' AS `entity_type`";
        $eidExpr = isset($cols['entity_id']) ? '`entity_id`' : '0 AS `entity_id`';

        $stmt = $this->pdo->prepare(
            "SELECT {$modExpr}, {$recExpr}, {$entExpr}, {$eidExpr} FROM {$quotedOutbox} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        if ($scrubPayload && isset($cols['payload_json'])) {
            $this->pdo->prepare("UPDATE {$quotedOutbox} SET `payload_json` = NULL WHERE `id` = :id")
                ->execute([':id' => $jobId]);
        }

        $mod = trim((string) (($row['module_name'] ?? '') ?: ($row['entity_type'] ?? '')));
        $rid = max((int) ($row['record_id'] ?? 0), (int) ($row['entity_id'] ?? 0));

        return ($mod !== '' && $rid > 0) ? ['module' => $mod, 'record_id' => $rid] : null;
    }

    /** @param list<string> $uuids */
    public function scrubAckedOutboxPayloads(string $outboxTable, array $uuids): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $outboxTable);
        if (!isset($cols['event_uuid'], $cols['payload_json'])) {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($outboxTable);
        $ph = implode(', ', array_fill(0, count($uuids), '?'));
        $this->pdo->prepare(
            "UPDATE {$quoted} SET `payload_json` = NULL WHERE `event_uuid` IN ({$ph}) AND `status` = 'acked'"
        )->execute($uuids);
    }

    /** @return list<array{module_name: string, record_id: int}> */
    public function evictLeaseAndReturnBoundTargets(
        string $leasesTable,
        string $leaseRecsTable,
        string $leaseUuid,
    ): array {
        $quotedLeases = SqlIdentifierValidator::quote($leasesTable);
        $quotedRecs = SqlIdentifierValidator::quote($leaseRecsTable);
        $stmt = $this->pdo->prepare("SELECT `module_name`, `record_id` FROM {$quotedRecs} WHERE `lease_uuid` = :lu");
        $stmt->execute([':lu' => $leaseUuid]);
        $boundRows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $boundRows[] = [
                'module_name' => (string) ($row['module_name'] ?? ''),
                'record_id'   => (int) ($row['record_id'] ?? 0),
            ];
        }

        $this->pdo->prepare("DELETE FROM {$quotedRecs} WHERE `lease_uuid` = :lu")->execute([':lu' => $leaseUuid]);
        $this->pdo->prepare("UPDATE {$quotedLeases} SET `status` = 'evicted' WHERE `lease_uuid` = :lu")
            ->execute([':lu' => $leaseUuid]);

        return $boundRows;
    }

    /** @return list<string> */
    public function findActiveLeaseUuidsForActorOrSession(
        string $leasesTable,
        ?int $actorId,
        ?string $sessionIdHash,
    ): array {
        $conds = [];
        $params = [];
        if ($actorId !== null && $actorId > 0) {
            $conds[] = '`actor_id` = :aid';
            $params[':aid'] = $actorId;
        }
        if ($sessionIdHash !== null && trim($sessionIdHash) !== '') {
            $conds[] = '`session_id_hash` = :sh';
            $params[':sh'] = trim($sessionIdHash);
        }
        if ($conds === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $leasesTable)) {
            return [];
        }
        $quotedLeases = SqlIdentifierValidator::quote($leasesTable);
        $stmt = $this->pdo->prepare(
            "SELECT `lease_uuid` FROM {$quotedLeases} "
            . "WHERE `status` IN ('pending', 'ready') AND (" . implode(' OR ', $conds) . ')'
        );
        $stmt->execute($params);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<int> */
    public function findExpiredEphemeralRecordIds(string $table, string $nowSec, int $limit = 200): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (!isset($cols['is_ephemeral'], $cols['ephemeral_expires_at'])) {
            return [];
        }
        $safeLimit = max(1, min(1000, $limit));
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$quoted} "
            . 'WHERE `is_ephemeral` = 1 AND `ephemeral_expires_at` IS NOT NULL '
            . "AND `ephemeral_expires_at` <= :now LIMIT {$safeLimit}"
        );
        $stmt->execute([':now' => $nowSec]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<array<string, mixed>> */
    public function listActiveLeasesForSweep(string $leasesTable, int $limit = 500): array
    {
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $leasesTable)) {
            return [];
        }
        $safeLimit = max(1, min(2000, $limit));
        $quotedLeases = SqlIdentifierValidator::quote($leasesTable);
        $stmt = $this->pdo->prepare(
            "SELECT `lease_uuid`, `principal_type`, `session_id_hash`, `expires_at` FROM {$quotedLeases} "
            . "WHERE `status` IN ('pending', 'ready') LIMIT {$safeLimit}"
        );
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function hasActiveHydrationLease(AppTier $tier, string $normMod, int $recordId): bool
    {
        $leasesTable = $tier->coreTable('ephemeral_leases');
        $recsTable = $tier->coreTable('ephemeral_lease_records');
        if (
            !SqlTableSchemaHelper::tableExists($this->pdo, $leasesTable)
            || !SqlTableSchemaHelper::tableExists($this->pdo, $recsTable)
        ) {
            return false;
        }

        $aliases = TierResidencyPolicy::moduleLeaseAliases($normMod);
        $ph = implode(', ', array_fill(0, count($aliases), '?'));
        $quotedLeases = SqlIdentifierValidator::quote($leasesTable);
        $quotedRecs = SqlIdentifierValidator::quote($recsTable);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$quotedRecs} lr "
            . "INNER JOIN {$quotedLeases} l ON l.`lease_uuid` = lr.`lease_uuid` "
            . "WHERE lr.`record_id` = ? AND lr.`module_name` IN ({$ph}) "
            . "AND l.`special_access` = 1 AND l.`status` IN ('pending', 'ready') "
            . 'AND l.`expires_at` > ? AND lr.`expires_at` > ? LIMIT 1'
        );
        $now = gmdate(self::TS_MICRO);
        $stmt->execute([$recordId, ...$aliases, $now, $now]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    public function hasPendingOutboxEvents(string $outboxTable, string $normMod, int $recordId): bool
    {
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $outboxTable)) {
            return false;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $outboxTable);
        $aliases = array_values(array_unique([
            ...TierResidencyPolicy::moduleLeaseAliases($normMod),
            rtrim($normMod, 's'),
        ]));
        $ph = implode(', ', array_fill(0, count($aliases), '?'));

        $matchClauses = [];
        $params = [];
        if (isset($cols['module_name'], $cols['record_id'])) {
            $matchClauses[] = "(`record_id` = ? AND `module_name` IN ({$ph}))";
            $params = array_merge($params, [$recordId, ...$aliases]);
        }
        if (isset($cols['entity_type'], $cols['entity_id'])) {
            $matchClauses[] = "(`entity_id` = ? AND `entity_type` IN ({$ph}))";
            $params = array_merge($params, [$recordId, ...$aliases]);
        }
        if ($matchClauses === []) {
            return false;
        }

        $quoted = SqlIdentifierValidator::quote($outboxTable);
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM {$quoted} WHERE `status` IN ('pending', 'processing', 'claimed') "
            . 'AND (' . implode(' OR ', $matchClauses) . ') LIMIT 1'
        );
        $stmt->execute($params);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    public function isRowMarkedEphemeral(string $tableName, int $recordId): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        if (!isset($cols['is_ephemeral'])) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare("SELECT `is_ephemeral` FROM {$quoted} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();

        return (int) ($val ?: 0) === 1;
    }

    public function scrubPendingWebhookOrderIfUnsettled(string $ordersTable, int $orderId): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        if (!isset($cols['payment_status'])) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($ordersTable);
        $stmt = $this->pdo->prepare("SELECT `payment_status`, `status` FROM {$quoted} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $payStatus = is_array($row) ? strtolower(trim((string) ($row['payment_status'] ?? ''))) : '';
        $ordStatus = is_array($row) ? strtolower(trim((string) ($row['status'] ?? ''))) : '';
        $awaitingWebhook = is_array($row)
            && $payStatus === 'pending'
            && !in_array($ordStatus, ['cancelled', 'delivered'], true);
        if (!$awaitingWebhook) {
            return false;
        }

        $sets = ["`billing_address` = '{}'", "`shipping_address` = '{}'"];
        foreach (['customer_note', 'shared_with', 'contact_email'] as $optNullCol) {
            if (isset($cols[$optNullCol])) {
                $sets[] = SqlIdentifierValidator::quote($optNullCol) . ' = NULL';
            }
        }
        $this->pdo->prepare("UPDATE {$quoted} SET " . implode(', ', $sets) . ' WHERE `id` = :id')
            ->execute([':id' => $orderId]);

        return true;
    }

    public function isContactReferencedByOrders(AppTier $tier, int $contactId): bool
    {
        $ordersTable = $tier->moduleTable('orders');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        if (!isset($cols['contact_id'])) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($ordersTable);
        $stmt = $this->pdo->prepare("SELECT 1 FROM {$quoted} WHERE `contact_id` = :cid LIMIT 1");
        $stmt->execute([':cid' => $contactId]);
        $found = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();

        return $found;
    }

    public function isSessionEnded(string $sessionsTable, string $sessionIdHash): bool
    {
        $cols = $sessionIdHash !== '' ? SqlTableSchemaHelper::getTableColumns($this->pdo, $sessionsTable) : [];
        if (!isset($cols['ended_at'])) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($sessionsTable);
        if (isset($cols['session_hash'])) {
            $stmt = $this->pdo->prepare(
                "SELECT `ended_at` FROM {$quoted} WHERE `session_hash` = :sh ORDER BY `id` DESC LIMIT 1"
            );
            $stmt->execute([':sh' => $sessionIdHash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            if (is_array($row)) {
                return $row['ended_at'] !== null;
            }
        }

        $idCol = isset($cols['session']) ? '`session`' : '`id`';
        $stmt = $this->pdo->prepare("SELECT {$idCol} FROM {$quoted} WHERE `ended_at` IS NULL LIMIT 300");
        $stmt->execute();
        $activeFound = false;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rawId) {
            if (hash_equals($sessionIdHash, hash('sha256', (string) $rawId))) {
                $activeFound = true;
                break;
            }
        }

        return !$activeFound;
    }

    public function deleteRowById(string $tableName, int $recordId): int
    {
        $quoted = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare("DELETE FROM {$quoted} WHERE `id` = :id");
        $stmt->execute([':id' => $recordId]);

        return $stmt->rowCount();
    }

    public function fetchSharedResourceRelativePath(string $tableName, int $recordId): ?string
    {
        $quoted = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare("SELECT `vault_relative_path` FROM {$quoted} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $rel = $stmt->fetchColumn();
        $stmt->closeCursor();

        return is_string($rel) && trim($rel) !== '' ? trim($rel) : null;
    }

    public function purgeConsumedOrExpiredNewsletterTokens(AppTier $tier): int
    {
        $tokensTable = $tier->prefix() . 'mod_form_tokens';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $tokensTable)) {
            return 0;
        }
        $quoted = SqlIdentifierValidator::quote($tokensTable);
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$quoted} WHERE `used_at` IS NOT NULL OR `revoked_at` IS NOT NULL OR `expires_at` <= :now"
        );
        $stmt->execute([':now' => gmdate(self::TS_MICRO)]);

        return $stmt->rowCount();
    }
}
