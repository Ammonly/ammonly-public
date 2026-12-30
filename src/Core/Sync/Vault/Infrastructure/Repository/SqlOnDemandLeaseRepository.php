<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Model\OnDemandLeaseContext;
use App\Core\Sync\Vault\Domain\Model\OnDemandPrincipalType;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * SQL Repository managing `{prefix}core_ephemeral_leases`, `{prefix}core_ephemeral_lease_records`,
 * and live session-table verification on `On-Demand` tiers.
 */
final readonly class SqlOnDemandLeaseRepository
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private const string SQL_SELECT_LEASE =
        'SELECT `id`, `lease_uuid`, `principal_type`, `actor_id`, `grant_selector`, `session_id_hash`, '
        . '`auth_log_id`, `status`, `denial_reason`, `hydrated_at`, `expires_at`, `special_access` FROM ';
    private const string SQL_SELECT_SHARED_RES =
        'SELECT r.`id`, r.`resource_uuid`, r.`grant_selector`, r.`grant_kind`, r.`source_tier`, '
        . 'r.`source_module`, r.`source_record_id`, r.`title`, r.`content_json`, '
        . 'r.`vault_relative_path`, r.`mime_type`, r.`file_size_bytes` FROM ';

    public function __construct(private PDO $pdo) {}

    public function verifyActiveUserAndSession(
        AppTier $tier, int $actorId, ?int $authLogId, string $rawSessionId,
    ): ?string {
        $email = $this->fetchActiveUserEmail($tier, $actorId);
        if ($email === null) {
            return null;
        }
        $authOk = $this->verifyAuthLogBinding($tier, $actorId, $authLogId);
        $sessOk = $authOk && $this->verifyLiveSessionRow($tier, $actorId, $rawSessionId);

        return $sessOk ? $email : null;
    }

    public function findActiveSessionLease(
        AppTier $tier,
        int $actorId,
        string $sessionIdHash,
    ): ?OnDemandLeaseContext {
        $table = $tier->coreTable('ephemeral_leases');
        if ($actorId <= 0 || $sessionIdHash === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $table)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT_LEASE . "{$quoted} "
            . "WHERE `principal_type` = 'authenticated_session' AND `actor_id` = :aid "
            . "AND `session_id_hash` = :sh AND `special_access` = 1 "
            . "AND `status` IN ('pending', 'ready', 'denied') AND `expires_at` > :now "
            . 'ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([':aid' => $actorId, ':sh' => $sessionIdHash, ':now' => gmdate(self::TS_MICRO)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $this->hydrateLeaseContext($tier, $row) : null;
    }

    public function findActiveDedicatedLinkLease(
        AppTier $tier,
        string $grantSelector,
        ?string $sessionIdHash = null,
    ): ?OnDemandLeaseContext {
        $table = $tier->coreTable('ephemeral_leases');
        $cleanSel = trim($grantSelector);
        if ($cleanSel === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $table)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $sessClause = ($sessionIdHash !== null && $sessionIdHash !== '') ? ' AND `session_id_hash` = :sh' : '';
        $params = [':gs' => $cleanSel, ':now' => gmdate(self::TS_MICRO)];
        if ($sessClause !== '') {
            $params[':sh'] = $sessionIdHash;
        }
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT_LEASE . "{$quoted} "
            . "WHERE `principal_type` = 'dedicated_link' AND `grant_selector` = :gs{$sessClause} "
            . "AND `special_access` = 1 AND `status` IN ('pending', 'ready', 'denied') "
            . 'AND `expires_at` > :now ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $this->hydrateLeaseContext($tier, $row) : null;
    }

    public function findLeaseByUuid(AppTier $tier, string $leaseUuid): ?OnDemandLeaseContext
    {
        $table = $tier->coreTable('ephemeral_leases');
        $clean = trim($leaseUuid);
        if ($clean === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $table)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT_LEASE . "{$quoted} WHERE `lease_uuid` = :lu AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':lu' => $clean]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $this->hydrateLeaseContext($tier, $row) : null;
    }

    /**
     * Inserts a new `pending` lease row and enqueues `ephemeral_hydration_request` in `{prefix}core_sync_outbox`.
     *
     * @param array<string, mixed> $leaseSpec
     * @param array<string, mixed> $outboxRequestPayload
     */
    public function createPendingLeaseWithOutboxRequest(
        AppTier $tier,
        array $leaseSpec,
        array $outboxRequestPayload,
    ): OnDemandLeaseContext {
        $table = $tier->coreTable('ephemeral_leases');
        $quoted = SqlIdentifierValidator::quote($table);
        $now = gmdate(self::TS_MICRO);
        $leaseUuid = trim((string) ($leaseSpec['lease_uuid'] ?? '')) ?: $this->generateUuidV4();
        $expiresAt = (string) ($leaseSpec['expires_at'] ?? gmdate(self::TS_MICRO, time() + 1800));
        $principal = $leaseSpec['principal_type'] instanceof OnDemandPrincipalType
            ? $leaseSpec['principal_type']
            : OnDemandPrincipalType::from((string) ($leaseSpec['principal_type'] ?? 'authenticated_session'));

        $rawHash = trim((string) ($leaseSpec['session_id_hash'] ?? ''));
        $sessionIdHash = $rawHash !== '' ? $rawHash : hash('sha256', 'lease:' . $leaseUuid);

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quoted} "
            . '(`lease_uuid`, `principal_type`, `actor_id`, `grant_selector`, `session_id_hash`, '
            . '`auth_log_id`, `status`, `expires_at`, `special_access`, `created_at`, `updated_at`) '
            . "VALUES (:lu, :pt, :aid, :gs, :sh, :lid, 'pending', :exp, 1, :cat, :uat)"
        );
        $stmt->execute([
            ':lu'  => $leaseUuid,
            ':pt'  => $principal->value,
            ':aid' => $leaseSpec['actor_id'] ?? null,
            ':gs'  => $leaseSpec['grant_selector'] ?? null,
            ':sh'  => $sessionIdHash,
            ':lid' => $leaseSpec['auth_log_id'] ?? null,
            ':exp' => $expiresAt,
            ':cat' => $now,
            ':uat' => $now,
        ]);
        $leaseRowId = (int) $this->pdo->lastInsertId();

        $outboxTable = $tier->coreTable('sync_outbox');
        if (SqlTableSchemaHelper::tableExists($this->pdo, $outboxTable)) {
            $payload = $outboxRequestPayload + [
                'lease_uuid'     => $leaseUuid,
                'principal_type' => $principal->value,
                'expires_at'     => $expiresAt,
            ];
            (new SqlCoreSyncOutboxRepository($this->pdo, $tier))
                ->enqueue('ephemeral_hydration_request', max(1, $leaseRowId), 'create', $payload);
        }

        return new OnDemandLeaseContext(
            tier:           $tier,
            principalType:  $principal,
            leaseUuid:      $leaseUuid,
            status:         'pending',
            expiresAt:      $expiresAt,
            actorId:        isset($leaseSpec['actor_id']) ? (int) $leaseSpec['actor_id'] : null,
            actorEmail:     isset($leaseSpec['actor_email']) ? (string) $leaseSpec['actor_email'] : null,
            sessionIdHash:  isset($leaseSpec['session_id_hash']) ? (string) $leaseSpec['session_id_hash'] : null,
            authLogId:      isset($leaseSpec['auth_log_id']) ? (int) $leaseSpec['auth_log_id'] : null,
            grantSelector:  isset($leaseSpec['grant_selector']) ? (string) $leaseSpec['grant_selector'] : null,
            grantKind:      isset($leaseSpec['grant_kind']) ? (string) $leaseSpec['grant_kind'] : null,
            allowedActions: is_array($leaseSpec['allowed_actions'] ?? null) ? $leaseSpec['allowed_actions'] : ['view'],
        );
    }

    /** @return list<int> */
    public function listLeasedRecordIds(AppTier $tier, string $leaseUuid, string $moduleName): array
    {
        $recsTable = $tier->coreTable('ephemeral_lease_records');
        $aliases = TierResidencyPolicy::moduleLeaseAliases($moduleName);
        if ($leaseUuid === '' || $aliases === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $recsTable)) {
            return [];
        }
        $ph = implode(', ', array_fill(0, count($aliases), '?'));
        $quoted = SqlIdentifierValidator::quote($recsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `record_id` FROM {$quoted} "
            . "WHERE `lease_uuid` = ? AND `module_name` IN ({$ph}) AND `expires_at` > ?"
        );
        $stmt->execute([$leaseUuid, ...$aliases, gmdate(self::TS_MICRO)]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return array<string, mixed>|null */
    public function findHydratedSharedResource(AppTier $tier, string $leaseUuid, string $grantSelector): ?array
    {
        $resTable = $tier->moduleTable('ephemeral_shared_resources');
        $recsTable = $tier->coreTable('ephemeral_lease_records');
        $ready = $leaseUuid !== ''
            && $grantSelector !== ''
            && SqlTableSchemaHelper::tableExists($this->pdo, $resTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $recsTable);
        if (!$ready) {
            return null;
        }
        $qRes = SqlIdentifierValidator::quote($resTable);
        $qRecs = SqlIdentifierValidator::quote($recsTable);
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT_SHARED_RES . "{$qRes} r "
            . "INNER JOIN {$qRecs} lr ON lr.`record_id` = r.`id` AND lr.`module_name` = 'ephemeral_shared_resources' "
            . 'WHERE lr.`lease_uuid` = :lu AND r.`grant_selector` = :gs AND r.`special_access` = 1 '
            . 'AND lr.`expires_at` > :now ORDER BY r.`id` DESC LIMIT 1'
        );
        $stmt->execute([':lu' => $leaseUuid, ':gs' => $grantSelector, ':now' => gmdate(self::TS_MICRO)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    private function fetchActiveUserEmail(AppTier $tier, int $actorId): ?string
    {
        $usersTable = $tier->moduleTable('users');
        if ($actorId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $usersTable)) {
            return null;
        }
        $quoted = SqlIdentifierValidator::quote($usersTable);
        $stmt = $this->pdo->prepare(
            "SELECT `email` FROM {$quoted} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $actorId]);
        $email = $stmt->fetchColumn();
        $stmt->closeCursor();
        $clean = is_string($email) ? strtolower(trim($email)) : '';

        return $clean !== '' ? $clean : null;
    }

    private function verifyAuthLogBinding(AppTier $tier, int $actorId, ?int $authLogId): bool
    {
        if ($authLogId === null || $authLogId <= 0) {
            return true;
        }
        $logsTable = $tier->logsTable('user_auth');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $logsTable)) {
            return true;
        }
        $quoted = SqlIdentifierValidator::quote($logsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `status`, `event_type` FROM {$quoted} WHERE `id` = :id AND `user_id` = :uid LIMIT 1"
        );
        $stmt->execute([':id' => $authLogId, ':uid' => $actorId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row)
            && (int) ($row['status'] ?? 0) === 1
            && strtolower(trim((string) ($row['event_type'] ?? 'login'))) !== 'logout';
    }

    private function verifyLiveSessionRow(AppTier $tier, int $actorId, string $rawSessionId): bool
    {
        $sessionsTable = $tier->sessionsTable();
        $cols = $rawSessionId !== '' ? SqlTableSchemaHelper::getTableColumns($this->pdo, $sessionsTable) : [];
        $sessionCol = null;
        if (isset($cols['session'])) {
            $sessionCol = '`session`';
        } elseif (isset($cols['id'])) {
            $sessionCol = '`id`';
        }
        if ($sessionCol === null || !isset($cols['ended_at'])) {
            return true;
        }
        $quoted = SqlIdentifierValidator::quote($sessionsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `user_id`, `ended_at` FROM {$quoted} WHERE {$sessionCol} = :sid ORDER BY `id` DESC LIMIT 1"
        );
        $stmt->execute([':sid' => $rawSessionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return true;
        }

        return $row['ended_at'] === null && (int) ($row['user_id'] ?? 0) === $actorId;
    }

    /** @param array<string, mixed> $row */
    private function hydrateLeaseContext(AppTier $tier, array $row): OnDemandLeaseContext
    {
        $principal = OnDemandPrincipalType::tryFrom((string) ($row['principal_type'] ?? ''))
            ?? OnDemandPrincipalType::AuthenticatedSession;
        $actorId = isset($row['actor_id']) && (int) $row['actor_id'] > 0 ? (int) $row['actor_id'] : null;

        return new OnDemandLeaseContext(
            tier:          $tier,
            principalType: $principal,
            leaseUuid:     (string) ($row['lease_uuid'] ?? ''),
            status:        (string) ($row['status'] ?? 'pending'),
            expiresAt:     (string) ($row['expires_at'] ?? ''),
            actorId:       $actorId,
            actorEmail:    $actorId !== null ? $this->fetchActiveUserEmail($tier, $actorId) : null,
            sessionIdHash: isset($row['session_id_hash']) ? (string) $row['session_id_hash'] : null,
            authLogId:     isset($row['auth_log_id']) && (int) $row['auth_log_id'] > 0
                ? (int) $row['auth_log_id']
                : null,
            grantSelector: isset($row['grant_selector']) ? (string) $row['grant_selector'] : null,
            denialReason:  isset($row['denial_reason']) ? (string) $row['denial_reason'] : null,
        );
    }

    private function generateUuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * Issues a short-lived `ready` Grace-Window lease for a newly placed order on an `On-Demand` tier.
     */
    public function registerPostCheckoutGraceWindowLease(
        AppTier $tier,
        int $orderId,
        string $orderNumber,
        int $ttlSeconds,
    ): void {
        $leasesTable = $tier->coreTable('ephemeral_leases');
        $recsTable = $tier->coreTable('ephemeral_lease_records');
        $ordersTable = $tier->moduleTable('orders');
        $ready = $orderId > 0
            && SqlTableSchemaHelper::tableExists($this->pdo, $leasesTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $recsTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $ordersTable);
        if (!$ready) {
            return;
        }

        $leaseUuid = $this->generateUuidV4();
        $expTs = time() + max(60, $ttlSeconds);
        $nowMicro = gmdate(self::TS_MICRO);
        $expMicro = gmdate(self::TS_MICRO, $expTs);
        $expSec = gmdate('Y-m-d H:i:s', $expTs);
        $qLeases = SqlIdentifierValidator::quote($leasesTable);
        $qRecs = SqlIdentifierValidator::quote($recsTable);

        $this->pdo->prepare(
            "INSERT INTO {$qLeases} (`lease_uuid`, `principal_type`, `actor_id`, `grant_selector`, `grant_kind`, "
            . '`session_id_hash`, `status`, `hydrated_at`, `expires_at`, `special_access`, `created_at`, `updated_at`) '
            . "VALUES (:lu, 'dedicated_link', NULL, :gs, 'order_tracking', :sh, 'ready', :hyd, :exp, 1, :now, :now2)"
        )->execute([
            ':lu'  => $leaseUuid,
            ':gs'  => mb_substr('grace:' . $orderId, 0, 32),
            ':sh'  => hash('sha256', 'order_grace:' . $orderId . ':' . $orderNumber),
            ':hyd' => $nowMicro, ':exp' => $expMicro, ':now' => $nowMicro, ':now2' => $nowMicro,
        ]);
        $this->pdo->prepare(
            "INSERT INTO {$qRecs} (`lease_uuid`, `module_name`, `record_id`, `expires_at`, `created_at`) "
            . "VALUES (:lu, 'orders', :rid, :exp, :now)"
        )->execute([':lu' => $leaseUuid, ':rid' => $orderId, ':exp' => $expMicro, ':now' => $nowMicro]);

        $ordCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        if (isset($ordCols['is_ephemeral'], $ordCols['ephemeral_expires_at'])) {
            $qOrders = SqlIdentifierValidator::quote($ordersTable);
            $this->pdo->prepare(
                "UPDATE {$qOrders} SET `is_ephemeral` = 1, `ephemeral_expires_at` = :exp WHERE `id` = :oid"
            )->execute([':exp' => $expSec, ':oid' => $orderId]);
        }
    }
}
