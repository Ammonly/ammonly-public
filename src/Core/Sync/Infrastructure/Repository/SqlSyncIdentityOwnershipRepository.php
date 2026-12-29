<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\SyncIdentityOwnershipRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL implementation of `SyncIdentityOwnershipRepositoryInterface` with batched multi-row co-owner writes.
 */
final readonly class SqlSyncIdentityOwnershipRepository implements SyncIdentityOwnershipRepositoryInterface
{
    private const string LOG_PREFIX = '[SqlSyncIdentityOwnershipRepository] ';
    private const string SAVEPOINT_CO_OWNERS = 'sp_sync_replace_co_owners';

    public function __construct(
        private PDO $pdo,
    ) {}

    public function findSystemUserIdByUsername(string $username, ?AppTier $tier = null): ?int
    {
        $effectiveTier = $tier ?? AppTier::from('cms');
        foreach ($this->resolveUserTablesForTier($effectiveTier) as $table) {
            if (!$this->hasTable($table)) {
                continue;
            }
            $safeTable = SqlIdentifierValidator::quote($table);
            $id = $this->queryScalar("SELECT `id` FROM {$safeTable} WHERE `username` = :u LIMIT 1", [
                ':u' => $username,
            ]);
            if ($id !== null && (int) $id > 0) {
                return (int) $id;
            }
        }

        return null;
    }

    /** {@inheritdoc} */
    public function fetchWorkspaceTicketContactIds(int $workspaceTicketId): array
    {
        $wsPrefix = AppTier::workspace()->prefix();
        if (!$this->hasTable(AppTier::workspace()->relationTable('tickets_contacts_records'))) {
            return [];
        }

        return $this->queryIntColumn(
            "SELECT `contact_id` FROM `{$wsPrefix}rel_tickets_contacts_records` WHERE `ticket_id` = :tid",
            [':tid' => $workspaceTicketId]
        );
    }

    /** {@inheritdoc} */
    public function replaceTargetTicketOwnerAndCoOwners(
        int $targetTicketId,
        int $ownerId,
        string $coOwnersJson,
        array $targetUserIds,
    ): void {
        unset($coOwnersJson);
        $startedTx = false;
        $usedSavepoint = false;
        try {
            if (!$this->pdo->inTransaction()) {
                $this->pdo->beginTransaction();
                $startedTx = true;
            } else {
                $this->pdo->exec('SAVEPOINT ' . self::SAVEPOINT_CO_OWNERS);
                $usedSavepoint = true;
            }

            $this->applyTargetOwnerAndCoOwnersBatch($targetTicketId, $ownerId, $targetUserIds);

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            } elseif ($usedSavepoint && $this->pdo->inTransaction()) {
                $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT_CO_OWNERS);
            }
        } catch (Exception $e) {
            $this->rollbackOwnerReplacement($startedTx, $usedSavepoint);
            error_log(self::LOG_PREFIX . $e->getMessage());
        }
    }

    /** @param list<int> $targetUserIds */
    private function applyTargetOwnerAndCoOwnersBatch(
        int $targetTicketId,
        int $ownerId,
        array $targetUserIds,
    ): void {
        $targetPrefix = AppTier::cms()->prefix();
        if (!$this->hasTable("{$targetPrefix}mod_tickets_records")) {
            return;
        }
        $this->pdo->prepare(
            "UPDATE `{$targetPrefix}mod_tickets_records` SET `owner` = :owner WHERE `id` = :id"
        )->execute([':owner' => $ownerId, ':id' => $targetTicketId]);
        if (!$this->hasTable("{$targetPrefix}mod_tickets_records_co_owners")) {
            return;
        }
        $this->pdo->prepare(
            "DELETE FROM `{$targetPrefix}mod_tickets_records_co_owners` "
            . "WHERE `record_id` = :rid AND `owner_type` = 'user'"
        )->execute([':rid' => $targetTicketId]);

        $cleanUids = array_values(array_unique(array_filter(
            array_map('intval', $targetUserIds),
            static fn(int $u): bool => $u > 0
        )));
        if ($cleanUids === []) {
            return;
        }
        $insertVerb = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';
        $tuples = [];
        $params = [];
        foreach ($cleanUids as $idx => $uid) {
            $rKey = ':rid' . $idx;
            $uKey = ':uid' . $idx;
            $tuples[] = "({$rKey}, 'user', {$uKey})";
            $params[$rKey] = $targetTicketId;
            $params[$uKey] = $uid;
        }
        $this->pdo->prepare(
            "{$insertVerb} `{$targetPrefix}mod_tickets_records_co_owners` (`record_id`, `owner_type`, `user_id`) "
            . 'VALUES ' . implode(', ', $tuples)
        )->execute($params);
    }

    private function rollbackOwnerReplacement(bool $startedTx, bool $usedSavepoint): void
    {
        try {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            } elseif ($usedSavepoint && $this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT_CO_OWNERS);
                $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT_CO_OWNERS);
            }
        } catch (Exception $rollbackError) {
            error_log(self::LOG_PREFIX . $rollbackError->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function fetchTargetTicketCoOwnerUserIds(int $targetTicketId): array
    {
        $targetPrefix = AppTier::cms()->prefix();
        if (!$this->hasTable($targetPrefix . 'mod_tickets_records_co_owners')) {
            return [];
        }

        return $this->queryIntColumn(
            "SELECT `user_id` FROM `{$targetPrefix}mod_tickets_records_co_owners` "
            . "WHERE `record_id` = :rid AND `owner_type` = 'user' AND `user_id` IS NOT NULL",
            [':rid' => $targetTicketId]
        );
    }

    public function linkWorkspaceTicketContact(int $workspaceTicketId, int $contactId, string $role): void
    {
        $wsPrefix = AppTier::workspace()->prefix();
        $insertVerb = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';

        try {
            $this->pdo->prepare(
                "{$insertVerb} `{$wsPrefix}rel_tickets_contacts_records` (`ticket_id`, `contact_id`, `role`) "
                . 'VALUES (:tid, :cid, :role)'
            )->execute([
                ':tid'  => $workspaceTicketId,
                ':cid'  => $contactId,
                ':role' => $role,
            ]);
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
        }
    }

    public function findTargetActorEntityIdByContact(int $contactId): ?int
    {
        $panelPrefix = AppTier::panel()->prefix();
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, AppTier::panel()->coreTable('sync_actors'), 'entity_id')) {
            return null;
        }
        $targetTier = AppTier::cms()->value;
        $entityId = $this->queryScalar(
            "SELECT `entity_id` FROM `{$panelPrefix}core_sync_actors` "
            . 'WHERE `tier` = :tier AND `related_contact_id` = :cid LIMIT 1',
            [':tier' => $targetTier, ':cid' => $contactId]
        );

        return ($entityId !== null && (int) $entityId > 0) ? (int) $entityId : null;
    }

    /** {@inheritdoc} */
    public function findWorkspaceContactRow(int $contactId): ?array
    {
        $wsPrefix = AppTier::workspace()->prefix();
        $cCols = array_keys(
            SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::workspace()->moduleTable('contacts'))
        );
        if ($cCols === []) {
            return null;
        }

        try {
            $cColSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cCols));
            $stmt = $this->pdo->prepare(
                "SELECT {$cColSql} FROM `{$wsPrefix}mod_contacts_records` WHERE `id` = :cid LIMIT 1"
            );
            $stmt->execute([':cid' => $contactId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());

            return null;
        }
    }

    public function findTargetUserIdByContactOrEmail(int $contactId, string $email): ?int
    {
        $targetUsersTable = AppTier::cms()->moduleTable('users');
        if (!$this->hasTable($targetUsersTable)) {
            return null;
        }

        $resolved = null;
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $targetUsersTable, 'contact_id')) {
            $byCid = $this->queryScalar(
                "SELECT `id` FROM `{$targetUsersTable}` WHERE `contact_id` = :cid LIMIT 1",
                [':cid' => $contactId]
            );
            $resolved = ($byCid !== null && (int) $byCid > 0) ? (int) $byCid : null;
        }

        $cleanEmail = strtolower(trim($email));
        if ($resolved === null && $cleanEmail !== '') {
            $uid = $this->queryScalar(
                "SELECT `id` FROM `{$targetUsersTable}` WHERE LOWER(`email`) = :email LIMIT 1",
                [':email' => $cleanEmail]
            );
            $resolved = ($uid !== null && (int) $uid > 0) ? (int) $uid : null;
        }

        return $resolved;
    }

    public function findWorkspaceContactIdForTargetUser(int $targetUserId): ?int
    {
        $panelPrefix = AppTier::panel()->prefix();
        $targetUsersTable = AppTier::cms()->moduleTable('users');
        $panelCoreSyncActorsTable = AppTier::panel()->coreTable('sync_actors');
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $panelCoreSyncActorsTable, 'related_contact_id')) {
            $cid = $this->queryScalar(
                "SELECT `related_contact_id` FROM `{$panelPrefix}core_sync_actors` "
                . 'WHERE `entity_id` = :uid AND `related_contact_id` IS NOT NULL LIMIT 1',
                [':uid' => $targetUserId]
            );
            if ($cid !== null && (int) $cid > 0) {
                return (int) $cid;
            }
        }

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $targetUsersTable, 'contact_id')) {
            $directCid = $this->queryScalar(
                "SELECT `contact_id` FROM `{$targetUsersTable}` WHERE `id` = :uid LIMIT 1",
                [':uid' => $targetUserId]
            );
            if ($directCid !== null && (int) $directCid > 0) {
                return (int) $directCid;
            }
        }

        return $this->findWorkspaceContactIdByTargetUserEmail($targetUserId);
    }

    private function findWorkspaceContactIdByTargetUserEmail(int $targetUserId): ?int
    {
        $wsPrefix = AppTier::workspace()->prefix();
        $wsContactsTable = AppTier::workspace()->moduleTable('contacts');
        $targetUsersTable = AppTier::cms()->moduleTable('users');
        if (!$this->hasTable($wsContactsTable) || !$this->hasTable($targetUsersTable)) {
            return null;
        }

        $email = $this->queryScalar("SELECT `email` FROM `{$targetUsersTable}` WHERE `id` = :uid LIMIT 1", [
            ':uid' => $targetUserId,
        ]);
        if (!is_string($email) || trim($email) === '') {
            return null;
        }

        $foundCid = $this->queryScalar(
            "SELECT `id` FROM `{$wsPrefix}mod_contacts_records` WHERE LOWER(`email`) = :email LIMIT 1",
            [':email' => strtolower(trim($email))]
        );

        return ($foundCid !== null && (int) $foundCid > 0) ? (int) $foundCid : null;
    }

    public function resolveUserFullName(int $userId, string $fallback, ?AppTier $tier = null): string
    {
        $effectiveTier = $tier ?? AppTier::from('workspace');
        foreach ($this->resolveUserTablesForTier($effectiveTier) as $uTable) {
            if (!$this->hasTable($uTable)) {
                continue;
            }
            $safeTable = SqlIdentifierValidator::quote($uTable);
            try {
                $stmt = $this->pdo->prepare(
                    "SELECT `first_name`, `last_name`, `username` FROM {$safeTable} WHERE `id` = :id LIMIT 1"
                );
                $stmt->execute([':id' => $userId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $full = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));

                    return $full !== '' ? $full : (string) ($row['username'] ?? $fallback);
                }
            } catch (Exception $e) {
                error_log(self::LOG_PREFIX . $e->getMessage());
            }
        }

        return $fallback;
    }

    /** @return list<string> */
    private function resolveUserTablesForTier(AppTier $tier): array
    {
        return $tier->isControlPlane()
            ? [AppTier::panel()->moduleTable('users'), AppTier::panel()->coreTable('user_records')]
            : [$tier->usersTable()];
    }

    private function hasTable(string $table): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $table);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<int>
     */
    private function queryIntColumn(string $sql, array $params): array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());

            return [];
        }
    }

    /** @param array<string, mixed> $params */
    private function queryScalar(string $sql, array $params): mixed
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $val = $stmt->fetchColumn();

            return $val === false ? null : $val;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());

            return null;
        }
    }
}
