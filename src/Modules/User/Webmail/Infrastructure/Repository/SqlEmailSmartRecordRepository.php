<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Webmail\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use InvalidArgumentException;
use PDO;

/**
 * Infrastructure SQL repository for Webmail smart record extraction, entity insertion,
 * M:N relation attachment, and source-email linkage.
 */
final readonly class SqlEmailSmartRecordRepository
{
    /** @var list<string> */
    private const array ALLOWED_MODULES = [
        'emails',
        'user_mailboxes',
        'contacts',
        'companies',
        'contracts',
        'tickets',
        'opportunities',
        'projects',
        'project_tasks',
        'leads',
        'deals',
        'tasks',
        'notes',
        'inquiries',
    ];

    private string $tierPrefix;

    public function __construct(
        private PDO $pdo,
        string $tierPrefix = 'c_',
    ) {
        $this->tierPrefix = SqlIdentifierValidator::assertIdentifier($tierPrefix);
    }

    public function userOwnsMailbox(int $userId, int $mailboxId): bool
    {
        $mboxTable = $this->moduleTable('user_mailboxes');
        if ($userId <= 0 || $mailboxId <= 0 || !SqlTableSchemaHelper::hasColumn($this->pdo, $mboxTable, 'owner')) {
            return false;
        }
        $quotedTable = SqlIdentifierValidator::quote($mboxTable);
        $stmt = $this->pdo->prepare("SELECT 1 FROM {$quotedTable} WHERE `id` = :id AND `owner` = :uid LIMIT 1");
        $stmt->execute([':id' => $mailboxId, ':uid' => $userId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array<string, mixed>|null */
    public function fetchEmailRow(int $emailId): ?array
    {
        $emailsTable = $this->moduleTable('emails');
        if ($emailId <= 0 || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return null;
        }
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $emailsTable));
        if ($cols === []) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($emailsTable);
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $accessSql = in_array('special_access', $cols, true) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$quotedTable} WHERE `id` = :id{$accessSql} LIMIT 1");
        $stmt->execute([':id' => $emailId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function fetchRecordForAccessCheck(string $module, int $recordId): ?array
    {
        if ($recordId <= 0) {
            return null;
        }
        $table = $this->moduleTable($module);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (!isset($cols['id'])) {
            return null;
        }
        $select = ['`id`'];
        foreach (['owner', 'co_owners', 'company_id', 'special_access'] as $aclCol) {
            if (isset($cols[$aclCol])) {
                $select[] = SqlIdentifierValidator::quote($aclCol);
            }
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $accessClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $select) . " FROM {$quotedTable} WHERE `id` = :id{$accessClause} LIMIT 1"
        );
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findContactByEmail(string $email): ?array
    {
        $contactsTable = $this->moduleTable('contacts');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $contactsTable);
        if ($email === '' || !isset($cols['email'])) {
            return null;
        }
        $hasCid = isset($cols['company_id']);
        $selCols = $hasCid ? ['id', 'company_id'] : ['id', 'organizations'];
        foreach (['owner', 'co_owners', 'special_access'] as $aclCol) {
            if (isset($cols[$aclCol]) && !in_array($aclCol, $selCols, true)) {
                $selCols[] = $aclCol;
            }
        }
        $quotedTable = SqlIdentifierValidator::quote($contactsTable);
        $sel = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $selCols));
        $stmt = $this->pdo->prepare(
            "SELECT {$sel} FROM {$quotedTable} WHERE LOWER(`email`) = :email AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if (!$hasCid && preg_match('/companies:(\d+)/', (string) ($row['organizations'] ?? ''), $m)) {
            $row['company_id'] = (int) $m[1];
        }

        return $row;
    }

    public function findCompanyIdByDomain(string $domain): int
    {
        $companiesTable = $this->moduleTable('companies');
        if ($domain === '' || !SqlTableSchemaHelper::hasColumn($this->pdo, $companiesTable, 'email')) {
            return 0;
        }
        $escapedDomain = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $domain);
        $hasWeb = SqlTableSchemaHelper::hasColumn($this->pdo, $companiesTable, 'website');
        $cond = $hasWeb
            ? "(`email` LIKE :dom ESCAPE '!' OR `website` LIKE :dom_web ESCAPE '!')"
            : "`email` LIKE :dom ESCAPE '!'";
        $params = $hasWeb
            ? [':dom' => '%@' . $escapedDomain, ':dom_web' => '%' . $escapedDomain . '%']
            : [':dom' => '%@' . $escapedDomain];
        $quotedTable = SqlIdentifierValidator::quote($companiesTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$quotedTable} WHERE {$cond} AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    public function findActiveContractId(int $companyId): ?int
    {
        $contractsTable = $this->moduleTable('contracts');
        if ($companyId <= 0 || !SqlTableSchemaHelper::hasColumn($this->pdo, $contractsTable, 'company_id')) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($contractsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM {$quotedTable} "
            . 'WHERE `company_id` = :cid AND `special_access` = 1 ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([':cid' => $companyId]);
        $id = (int) $stmt->fetchColumn();

        return $id > 0 ? $id : null;
    }

    public function resolveDefaultStageId(string $moduleName, int $fallback = 1): int
    {
        $stagesTable = $this->tierPrefix . 'core_process_stages';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $stagesTable);
        if (!isset($cols['id'])) {
            return $fallback;
        }
        $quotedTable = SqlIdentifierValidator::quote($stagesTable);
        $where = isset($cols['module_name']) ? 'WHERE `module_name` = :mod' : '';
        $order = isset($cols['sort_order']) ? 'ORDER BY `sort_order` ASC, `id` ASC' : 'ORDER BY `id` ASC';
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$quotedTable} {$where} {$order} LIMIT 1");
        $stmt->execute($where !== '' ? [':mod' => $moduleName] : []);
        $id = (int) $stmt->fetchColumn();

        return $id > 0 ? $id : $fallback;
    }

    public function resolveFirstAvailableRecordId(string $moduleName, int $fallback = 1): int
    {
        if (!SqlModuleCatalogReader::isRealDriver($this->pdo) || !in_array($moduleName, self::ALLOWED_MODULES, true)) {
            return $fallback;
        }
        $table = $this->moduleTable($moduleName);
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (!isset($cols['id'])) {
            return $fallback;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $where = isset($cols['special_access']) ? 'WHERE `special_access` = 1' : '';
        $stmt = $this->pdo->query("SELECT MIN(`id`) FROM {$quotedTable} {$where}");
        $id = $stmt !== false ? (int) $stmt->fetchColumn() : 0;

        return $id > 0 ? $id : $fallback;
    }

    /** @param array<string, mixed> $values */
    public function insertEntityRow(string $targetModule, array $values): int
    {
        $table = $this->moduleTable($targetModule);
        $schemaCols = SqlModuleCatalogReader::isRealDriver($this->pdo)
            ? array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table))
            : [];
        if ($schemaCols === []) {
            throw new InvalidArgumentException("Schema introspection returned no columns for {$targetModule}.");
        }
        $filtered = array_intersect_key($values, array_flip($schemaCols));
        if ($filtered === []) {
            throw new InvalidArgumentException("No valid columns provided for {$targetModule} insert.");
        }
        $cols = array_map(
            static fn(string $c): string => SqlIdentifierValidator::assertIdentifier($c),
            array_keys($filtered)
        );
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $valSql = ':' . implode(', :', $cols);
        $params = [];
        foreach ($filtered as $k => $v) {
            $params[":{$k}"] = $v;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $this->pdo->prepare("INSERT INTO {$quotedTable} ({$colSql}) VALUES ({$valSql})")->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function attachTicketRequesterContact(int $ticketId, int $contactId): void
    {
        $pivotTable = $this->relTable('tickets_contacts');
        $hasPivot = SqlTableSchemaHelper::hasColumn($this->pdo, $pivotTable, 'ticket_id');
        if ($ticketId <= 0 || $contactId <= 0 || !$hasPivot) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($pivotTable);
        $verb = $this->insertIgnoreVerb();
        $this->pdo->prepare(
            "{$verb} {$quotedTable} (`ticket_id`, `contact_id`, `role`) VALUES (:tid, :cid, 'requester')"
        )->execute([':tid' => $ticketId, ':cid' => $contactId]);
    }

    public function attachCompanyContactRelation(int $companyId, int $contactId): void
    {
        $compPivot = $this->relTable('companies_contacts');
        $hasPivot = SqlTableSchemaHelper::hasColumn($this->pdo, $compPivot, 'company_id');
        if ($companyId <= 0 || $contactId <= 0 || !$hasPivot) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($compPivot);
        $verb = $this->insertIgnoreVerb();
        $this->pdo->prepare("{$verb} {$quotedTable} (`company_id`, `contact_id`) VALUES (:c, :k)")
            ->execute([':c' => $companyId, ':k' => $contactId]);
    }

    public function linkEmailToCreatedEntity(
        int $emailId,
        string $linkColumn,
        int $recordId,
        ?int $companyId = null
    ): void {
        $emailsTable = $this->moduleTable('emails');
        if ($emailId <= 0 || $recordId <= 0 || !SqlTableSchemaHelper::hasColumn($this->pdo, $emailsTable, 'id')) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($emailsTable);
        if (
            $linkColumn !== ''
            && SqlIdentifierValidator::isValid($linkColumn)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $emailsTable, $linkColumn)
        ) {
            $quotedCol = SqlIdentifierValidator::quote($linkColumn);
            $this->pdo->prepare("UPDATE {$quotedTable} SET {$quotedCol} = :rid WHERE `id` = :eid")
                ->execute([':rid' => $recordId, ':eid' => $emailId]);
        }
        $hasCompanyCol = SqlTableSchemaHelper::hasColumn($this->pdo, $emailsTable, 'company_id');
        if ($companyId !== null && $companyId > 0 && $hasCompanyCol) {
            $this->pdo->prepare(
                "UPDATE {$quotedTable} SET `company_id` = COALESCE(`company_id`, :cid) WHERE `id` = :eid"
            )->execute([':cid' => $companyId, ':eid' => $emailId]);
        }
    }

    public function moduleTable(string $module): string
    {
        if (!in_array($module, self::ALLOWED_MODULES, true)) {
            throw new InvalidArgumentException("Unsupported smart-record module: {$module}");
        }

        return SqlIdentifierValidator::assertIdentifier($this->tierPrefix . 'mod_' . $module . '_records');
    }

    private function relTable(string $relation): string
    {
        return SqlIdentifierValidator::assertIdentifier($this->tierPrefix . 'rel_' . $relation . '_records');
    }

    private function insertIgnoreVerb(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';
    }
}
