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
 * SQL implementation of SyncIdentityOwnershipRepositoryInterface.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlSyncIdentityOwnershipRepository implements SyncIdentityOwnershipRepositoryInterface
{
    private const string LOG_PREFIX = '[SqlSyncIdentityOwnershipRepository] ';
    private const string SAVEPOINT_CO_OWNERS = 'sp_sync_replace_co_owners';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function findSystemUserIdByUsername(string $username, ?AppTier $tier = null): ?int
    {
        $effectiveTier = $tier ?? AppTier::from('helpdesk');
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
    public function fetchCrmTicketContactIds(int $crmTicketId): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        if (!$this->hasTable(AppTier::crm()->relationTable('tickets_contacts_records'))) {
            return [];
        }

        return $this->queryIntColumn(
            "SELECT `contact_id` FROM `{$crmPrefix}rel_tickets_contacts_records` WHERE `ticket_id` = :tid",
            [':tid' => $crmTicketId]
        );
    }

    /** {@inheritdoc} */
    public function replaceHelpdeskTicketOwnerAndCoOwners(
        int $helpdeskTicketId,
        int $ownerId,
        string $coOwnersJson,
        array $helpdeskUserIds
    ): void {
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

            $this->executeHelpdeskOwnerAndCoOwnersReplacement(
                $helpdeskTicketId,
                $ownerId,
                $coOwnersJson,
                $helpdeskUserIds
            );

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

    /**
     * @param list<int> $helpdeskUserIds
     */
    private function executeHelpdeskOwnerAndCoOwnersReplacement(
        int $helpdeskTicketId,
        int $ownerId,
        string $coOwnersJson,
        array $helpdeskUserIds
    ): void {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $this->pdo->prepare(
            "UPDATE `{$helpdeskPrefix}mod_tickets_records` SET `owner` = :owner, `co_owners` = :co WHERE `id` = :id"
        )->execute([':owner' => $ownerId, ':co' => $coOwnersJson, ':id' => $helpdeskTicketId]);

        $this->pdo->prepare(
            "DELETE FROM `{$helpdeskPrefix}mod_tickets_records_co_owners` WHERE `record_id` = :rid "
                . "AND `owner_type` = 'user'"
        )->execute([':rid' => $helpdeskTicketId]);

        $insertVerb = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';
        $insStmt = $this->pdo->prepare(
            "{$insertVerb} `{$helpdeskPrefix}mod_tickets_records_co_owners` (`record_id`, `owner_type`, `user_id`) "
            . "VALUES (:rid, 'user', :uid)"
        );
        foreach ($helpdeskUserIds as $hdUid) {
            $insStmt->execute([':rid' => $helpdeskTicketId, ':uid' => $hdUid]);
        }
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
    public function fetchHelpdeskTicketCoOwnerUserIds(int $helpdeskTicketId): array
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        if (!$this->hasTable(AppTier::helpdesk()->prefix() . 'mod_tickets_records_co_owners')) {
            return [];
        }

        return $this->queryIntColumn(
            "SELECT `user_id` FROM `{$helpdeskPrefix}mod_tickets_records_co_owners` "
            . "WHERE `record_id` = :rid AND `owner_type` = 'user' AND `user_id` IS NOT NULL",
            [':rid' => $helpdeskTicketId]
        );
    }

    public function linkCrmTicketContact(int $crmTicketId, int $contactId, string $role): void
    {
        $crmPrefix = AppTier::crm()->prefix();
        $insertVerb = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';

        try {
            $this->pdo->prepare(
                "{$insertVerb} `{$crmPrefix}rel_tickets_contacts_records` (`ticket_id`, `contact_id`, `role`) "
                . 'VALUES (:tid, :cid, :role)'
            )->execute([
                ':tid'  => $crmTicketId,
                ':cid'  => $contactId,
                ':role' => $role,
            ]);
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
        }
    }

    public function findHelpdeskActorEntityIdByContact(int $contactId): ?int
    {
        $panelPrefix = AppTier::panel()->prefix();
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, AppTier::panel()->coreTable('sync_actors'), 'entity_id')) {
            return null;
        }
        $entityId = $this->queryScalar(
            "SELECT `entity_id` FROM `{$panelPrefix}core_sync_actors` "
            . "WHERE `tier` = 'helpdesk' AND `related_contact_id` = :cid LIMIT 1",
            [':cid' => $contactId]
        );

        return ($entityId !== null && (int) $entityId > 0) ? (int) $entityId : null;
    }

    /** {@inheritdoc} */
    public function findCrmContactRow(int $contactId): ?array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $cCols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::crm()->moduleTable('contacts')));
        if ($cCols === []) {
            return null;
        }

        try {
            $cColSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cCols));
            $stmt = $this->pdo->prepare("SELECT {$cColSql} FROM `{$crmPrefix}mod_contacts_records` WHERE `id` = :cid "
                . "LIMIT 1");
            $stmt->execute([':cid' => $contactId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
            return null;
        }
    }

    public function findHelpdeskUserIdByContactOrEmail(int $contactId, string $email): ?int
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        if (!$this->hasTable(AppTier::helpdesk()->moduleTable('users'))) {
            return null;
        }

        $resolved = null;
        if (SqlTableSchemaHelper::hasColumn($this->pdo, AppTier::helpdesk()->moduleTable('users'), 'contact_id')) {
            $byCid = $this->queryScalar(
                "SELECT `id` FROM `{$helpdeskPrefix}mod_users_records` WHERE `contact_id` = :cid LIMIT 1",
                [':cid' => $contactId]
            );
            $resolved = ($byCid !== null && (int) $byCid > 0) ? (int) $byCid : null;
        }

        $cleanEmail = strtolower(trim($email));
        if ($resolved === null && $cleanEmail !== '') {
            $uid = $this->queryScalar(
                "SELECT `id` FROM `{$helpdeskPrefix}mod_users_records` WHERE LOWER(`email`) = :email LIMIT 1",
                [':email' => $cleanEmail]
            );
            $resolved = ($uid !== null && (int) $uid > 0) ? (int) $uid : null;
        }

        return $resolved;
    }

    public function findCrmContactIdForHelpdeskUser(int $helpdeskUserId): ?int
    {
        $panelPrefix = AppTier::panel()->prefix();
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $panelCoreSyncActorsTable = AppTier::panel()->coreTable('sync_actors');
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $panelCoreSyncActorsTable, 'related_contact_id')) {
            $cid = $this->queryScalar(
                "SELECT `related_contact_id` FROM `{$panelPrefix}core_sync_actors` "
                . "WHERE `tier` = 'helpdesk' AND `entity_id` = :uid AND `related_contact_id` IS NOT NULL LIMIT 1",
                [':uid' => $helpdeskUserId]
            );
            if ($cid !== null && (int) $cid > 0) {
                return (int) $cid;
            }
        }

        if (SqlTableSchemaHelper::hasColumn($this->pdo, AppTier::helpdesk()->moduleTable('users'), 'contact_id')) {
            $directCid = $this->queryScalar(
                "SELECT `contact_id` FROM `{$helpdeskPrefix}mod_users_records` WHERE `id` = :uid LIMIT 1",
                [':uid' => $helpdeskUserId]
            );
            if ($directCid !== null && (int) $directCid > 0) {
                return (int) $directCid;
            }
        }

        return $this->findCrmContactIdByHelpdeskUserEmail($helpdeskUserId);
    }

    private function findCrmContactIdByHelpdeskUserEmail(int $helpdeskUserId): ?int
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $crmPrefix = AppTier::crm()->prefix();
        $crmContactsTable = AppTier::crm()->moduleTable('contacts');
        $helpdeskUsersTable = AppTier::helpdesk()->moduleTable('users');
        if (!$this->hasTable($crmContactsTable) || !$this->hasTable($helpdeskUsersTable)) {
            return null;
        }

        $email = $this->queryScalar("SELECT `email` FROM `{$helpdeskPrefix}mod_users_records` WHERE `id` = :uid "
            . "LIMIT 1", [
            ':uid' => $helpdeskUserId,
        ]);
        if (!is_string($email) || trim($email) === '') {
            return null;
        }

        $foundCid = $this->queryScalar(
            "SELECT `id` FROM `{$crmPrefix}mod_contacts_records` WHERE LOWER(`email`) = :email LIMIT 1",
            [':email' => strtolower(trim($email))]
        );

        return ($foundCid !== null && (int) $foundCid > 0) ? (int) $foundCid : null;
    }

    public function resolveUserFullName(int $userId, string $fallback, ?AppTier $tier = null): string
    {
        $effectiveTier = $tier ?? AppTier::from('crm');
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

    /**
     * @return list<string>
     */
    private function resolveUserTablesForTier(AppTier $tier): array
    {
        return $tier === AppTier::from('panel')
            ? [AppTier::panel()->moduleTable('users'), AppTier::panel()->coreTable('user_records')]
            : [$tier->usersTable()];
    }

    private function hasTable(string $table): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $table) !== [];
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

    /**
     * @param array<string, mixed> $params
     */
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
