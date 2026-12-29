<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Repository\SqlRecordSharedEmailRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;
use PDO;
use PDOException;

/**
 * Low-level multi-tier SQL lookup helper for `SyncOwnershipResolverService`.
 *
 * Resolves user identities, related entity owners (`company`, `contact`, `partner`, `supplier`),
 * linked contacts, and `{prefix}core_record_shared_emails` rows without hardcoding business logic.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlSyncOwnershipLookupRepository
{
    public function __construct(private ?PDO $pdo = null)
    {
    }

    public function getPdo(): ?PDO
    {
        return $this->pdo;
    }

    /**
     * @return array{first_name: string, last_name: string, email: string}|null
     */
    public function findTierUserPerson(string $tier, int $userId): ?array
    {
        $tierObj = AppTier::tryFromProfile(strtolower(trim($tier))) ?? AppTier::from('panel');
        $table = $tierObj->usersTable();
        $cols = ($this->pdo !== null && $userId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($this->pdo === null || !isset($cols['email'])) {
            return null;
        }
        $fnCol = isset($cols['first_name']) ? '`first_name`' : "'' AS `first_name`";
        $lnCol = isset($cols['last_name']) ? '`last_name`' : "'' AS `last_name`";
        try {
            $stmt = $this->pdo->prepare("SELECT {$fnCol}, {$lnCol}, `email` FROM `{$table}` WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $this->formatPersonRow($row) : null;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    public function findTierUserIdByEmail(string $tier, string $email): ?int
    {
        $clean = strtolower(trim($email));
        $tierObj = AppTier::tryFromProfile(strtolower(trim($tier))) ?? AppTier::from('panel');
        $table = $tierObj->usersTable();
        $cols = ($this->pdo !== null && $clean !== '')
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($this->pdo === null || !isset($cols['email'])) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare("SELECT `id` FROM `{$table}` WHERE LOWER(`email`) = :e LIMIT 1");
            $stmt->execute([':e' => $clean]);
            $id = $stmt->fetchColumn();
            $stmt->closeCursor();

            return ($id !== false && (int) $id > 0) ? (int) $id : null;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    /**
     * Resolves `owner` and `co_owners` from a related entity in `$tier` (`company`, `contact`, `partner`, `supplier`).
     *
     * @return array{owner: int|null, co_owners: list<int>}
     */
    public function findRelatedEntityOwnership(string $tier, string $entityKind, int $entityId): array
    {
        $prefix = (AppTier::tryFromProfile(strtolower(trim($tier))) ?? AppTier::from('workspace'))->prefix();
        $table = match ($entityKind) {
            'company'  => "{$prefix}mod_companies_records",
            'contact'  => "{$prefix}mod_contacts_records",
            'partner'  => "{$prefix}mod_partners_records",
            'supplier' => "{$prefix}mod_suppliers_records",
            default    => '',
        };
        $cols = ($this->pdo !== null && $entityId > 0 && $table !== '')
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($this->pdo === null || !isset($cols['owner'])) {
            return ['owner' => null, 'co_owners' => []];
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $table, $quotedTable);
        try {
            $stmt = $this->pdo->prepare("SELECT `owner`, {$coSelect} FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $entityId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $owner = is_array($row) && isset($row['owner']) && (int) $row['owner'] > 0 ? (int) $row['owner'] : null;
            $coOwners = is_array($row) && isset($row['co_owners'])
                ? JsonArrayHelper::toIntList($row['co_owners'])
                : [];

            return ['owner' => $owner, 'co_owners' => $coOwners];
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return ['owner' => null, 'co_owners' => []];
        }
    }

    /**
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    public function fetchContactPersons(string $tier, int $contactId): array
    {
        $prefix = (AppTier::tryFromProfile(strtolower(trim($tier))) ?? AppTier::from('workspace'))->prefix();
        $table = "{$prefix}mod_contacts_records";
        $cols = ($this->pdo !== null && $contactId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($this->pdo === null || !isset($cols['email'])) {
            return [];
        }
        $fnCol = isset($cols['first_name']) ? '`first_name`' : "'' AS `first_name`";
        $lnCol = isset($cols['last_name']) ? '`last_name`' : "'' AS `last_name`";
        try {
            $stmt = $this->pdo->prepare("SELECT {$fnCol}, {$lnCol}, `email` FROM `{$table}` WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $contactId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            $person = is_array($row) ? $this->formatPersonRow($row) : null;

            return $person !== null ? [$person] : [];
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    /**
     * @return list<array{first_name: string, last_name: string, email: string}>
     */
    public function fetchCrmTicketLinkedContacts(int $crmTicketId): array
    {
        $crmPrefix = AppTier::workspace()->prefix();
        $crmRelationTicketsContactsRecordsTable = AppTier::workspace()->relationTable('tickets_contacts_records');
        $hasTables = $this->pdo !== null
            && $crmTicketId > 0
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $crmRelationTicketsContactsRecordsTable) !== []
            && SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::workspace()->moduleTable('contacts')) !== [];
        if (!$hasTables || $this->pdo === null) {
            return [];
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT c.`first_name`, c.`last_name`, c.`email` '
                . "FROM `{$crmPrefix}rel_tickets_contacts_records` r "
                . "INNER JOIN `{$crmPrefix}mod_contacts_records` c ON c.`id` = r.`contact_id` "
                . 'WHERE r.`ticket_id` = :tid ORDER BY r.`id` ASC'
            );
            $stmt->execute([':tid' => $crmTicketId]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $person = $this->formatPersonRow($row);
                if ($person !== null) {
                    $out[] = $person;
                }
            }

            return $out;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    /**
     * @return array{first_name: string, last_name: string, email: string}|null
     */
    public function fetchCompanyPerson(string $tier, int $companyId): ?array
    {
        $prefix = (AppTier::tryFromProfile(strtolower(trim($tier))) ?? AppTier::from('workspace'))->prefix();
        $table = "{$prefix}mod_companies_records";
        $cols = ($this->pdo !== null && $companyId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if ($this->pdo === null || !isset($cols['email'])) {
            return null;
        }
        $nameCol = "'' AS `name`";
        if (isset($cols['name'])) {
            $nameCol = '`name`';
        } elseif (isset($cols['company_name'])) {
            $nameCol = '`company_name` AS `name`';
        }
        try {
            $stmt = $this->pdo->prepare("SELECT {$nameCol}, `email` FROM `{$table}` WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $companyId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return is_array($row) ? $this->formatCompanyRow($row) : null;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    public function resolveFallbackUserId(string $targetTier, int $configuredFallback = 0): int
    {
        if ($configuredFallback > 0 || $this->pdo === null) {
            return $configuredFallback > 0 ? $configuredFallback : 1;
        }
        $tierObj = AppTier::tryFromProfile(strtolower(trim($targetTier))) ?? AppTier::from('workspace');
        $settingId = $tierObj === AppTier::from('workspace') ? $this->resolveDefaultCrmOwnerSetting() : 0;
        if ($settingId > 0) {
            return $settingId;
        }

        return $this->querySynchronizacjaUserId($tierObj->usersTable()) ?? 1;
    }

    private function resolveDefaultCrmOwnerSetting(): int
    {
        $crmPrefix = AppTier::workspace()->prefix();
        $panelPrefix = AppTier::panel()->prefix();
        $crmRaw = RuntimeSettingResolver::getString('sync.default_workspace_owner_id', $this->pdo, $crmPrefix, '');
        if (is_numeric($crmRaw) && (int) $crmRaw > 0) {
            return (int) $crmRaw;
        }

        $panelRaw = RuntimeSettingResolver::getString('sync.default_workspace_owner_id', $this->pdo, $panelPrefix, '');

        return (is_numeric($panelRaw) && (int) $panelRaw > 0) ? (int) $panelRaw : 0;
    }

    /**
     * @param list<array{first_name: string, last_name: string, email: string}> $entries
     */
    public function syncSharedEmailsIndex(string $targetTier, string $targetModule, int $recordId, array $entries): void
    {
        if ($this->pdo === null || $recordId <= 0) {
            return;
        }
        $prefix = (AppTier::tryFromProfile(strtolower(trim($targetTier))) ?? AppTier::from('panel'))->prefix();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, "{$prefix}core_record_shared_emails") === []) {
            return;
        }
        (new SqlRecordSharedEmailRepository($this->pdo, $prefix))->syncSharedEmails(
            $targetModule,
            $recordId,
            $entries
        );
    }

    private function querySynchronizacjaUserId(string $table): ?int
    {
        if ($this->pdo === null || SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare("SELECT `id` FROM `{$table}` WHERE `username` = 'synchronizacja' LIMIT 1");
            $stmt->execute();
            $id = $stmt->fetchColumn();
            $stmt->closeCursor();

            return ($id !== false && (int) $id > 0) ? (int) $id : null;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return null;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{first_name: string, last_name: string, email: string}|null
     */
    private function formatCompanyRow(array $row): ?array
    {
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return [
            'first_name' => trim((string) ($row['name'] ?? '')),
            'last_name'  => '',
            'email'      => $email,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{first_name: string, last_name: string, email: string}|null
     */
    private function formatPersonRow(array $row): ?array
    {
        $email = strtolower(trim((string) ($row['email'] ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return [
            'first_name' => trim((string) ($row['first_name'] ?? '')),
            'last_name'  => trim((string) ($row['last_name'] ?? '')),
            'email'      => $email,
        ];
    }
}
