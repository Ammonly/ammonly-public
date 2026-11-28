<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Enforces BOLA, mailbox ownership/sharing, and Helpdesk tenant isolation for record-email operations.
 */
final readonly class RecordEmailAccessPolicy
{
    private const string SQL_DENY = ' AND 1 = 0';
    private const array EMAIL_AUTH_COLS = [
        'id',
        'owner',
        'mailbox_id',
        'co_owners',
        'company_id',
        'special_access',
    ];

    public function __construct(
        private ?PDO $pdo,
        private string $tablePrefix,
        private PermissionGuard $guard = new PermissionGuard(),
    ) {
    }

    /**
     * Appends mailbox visibility SQL predicates for active user context.
     *
     * @param array<string, mixed> $params
     */
    public function appendMailboxScope(string $mailboxTable, ?PermissionContext $context, array &$params): string
    {
        if ($context === null || !$context->isAuthenticated()) {
            return self::SQL_DENY;
        }

        $companySql = $this->buildHelpdeskCompanyClause($mailboxTable, '', $context, $params, ':_mbox_cid');
        if (
            $companySql === self::SQL_DENY
            || !$context->ownerScopeEnabled
            || $this->guard->canTool($context, 'bypass_owner_scope')
        ) {
            return $companySql;
        }

        $params[':_mbox_uid'] = $context->actorUserId;
        $predicates = ['`owner` = :_mbox_uid'];
        $coExpr = $this->buildCoOwnerPredicate('`co_owners`', ':_mbox_co_uid', $mailboxTable, $context, $params);
        if ($coExpr !== null) {
            $predicates[] = $coExpr;
        }
        if ($this->hasSharedWebmailAccess($context)) {
            $predicates[] = '`is_shared` = 1';
        }

        return $companySql . ' AND (' . implode(' OR ', $predicates) . ')';
    }

    /**
     * Appends email record visibility SQL predicates for active user context.
     *
     * @param array<string, mixed> $params
     */
    public function appendEmailScope(string $emailsTable, ?PermissionContext $context, array &$params): string
    {
        if ($context === null || !$context->isAuthenticated()) {
            return self::SQL_DENY;
        }

        $companySql = $this->buildHelpdeskCompanyClause($emailsTable, '', $context, $params, ':_em_cid');
        if (
            $companySql === self::SQL_DENY
            || !$context->ownerScopeEnabled
            || $this->guard->canTool($context, 'bypass_owner_scope')
        ) {
            return $companySql;
        }

        $params[':_em_uid'] = $context->actorUserId;
        $predicates = ['`owner` = :_em_uid'];
        $coExpr = $this->buildCoOwnerPredicate('`co_owners`', ':_em_co_uid', $emailsTable, $context, $params);
        if ($coExpr !== null) {
            $predicates[] = $coExpr;
        }
        $mailboxSubquery = $this->buildAccessibleMailboxSubquery($emailsTable, $context, $params);
        if ($mailboxSubquery !== null) {
            $predicates[] = $mailboxSubquery;
        }

        return $companySql . ' AND (' . implode(' OR ', $predicates) . ')';
    }

    /**
     * Verifies whether the actor can link or unlink a target email message.
     */
    public function canEditEmail(
        int $emailId,
        ?PermissionContext $context,
        ?PermissionGuard $guardOverride = null
    ): bool {
        if ($context === null || !$context->isAuthenticated()) {
            return false;
        }

        $activeGuard = $guardOverride ?? $this->guard;
        $emailRow = ($this->pdo !== null && $emailId > 0)
            ? $this->fetchEmailAuthRow($emailId)
            : null;
        if ($emailRow === null || !$this->passesHelpdeskRowCheck($emailRow, $context, $activeGuard)) {
            return false;
        }

        $emailRow['module_name'] = 'emails';

        return $this->isEmailAccessibleToActor($emailRow, $context, $activeGuard)
            && $activeGuard->canRecord($context, $emailRow, 'edit');
    }

    /**
     * Verifies target record existence (`special_access = 1`), Helpdesk company isolation, and BOLA.
     */
    public function canAccessTargetRecord(
        string $moduleName,
        int $recordId,
        ?PermissionContext $context,
        string $operation = 'read',
        ?PermissionGuard $guardOverride = null
    ): bool {
        if ($this->pdo === null || $context === null || !$context->isAuthenticated() || $recordId <= 0) {
            return false;
        }
        $activeGuard = $guardOverride ?? $this->guard;
        $targetTable = $this->tablePrefix . 'mod_' . $moduleName . '_records';
        if (
            !\App\Core\Database\Security\SqlIdentifierValidator::isValid($targetTable)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $targetTable) === []
        ) {
            return $activeGuard->canRecord(
                $context,
                ['id' => $recordId, 'owner' => -1, 'module_name' => $moduleName],
                $operation
            );
        }
        $row = SqlTableSchemaHelper::fetchRecordById($this->pdo, $targetTable, $recordId);

        return $row !== null
            && (int) ($row['special_access'] ?? 1) === 1
            && $this->passesHelpdeskRowCheck($row, $context, $activeGuard)
            && $activeGuard->canRecord($context, $row + ['module_name' => $moduleName], $operation);
    }

    /** @param array<string, mixed> $params */
    private function buildHelpdeskCompanyClause(
        string $table,
        string $aliasPrefix,
        PermissionContext $context,
        array &$params,
        string $paramName
    ): string {
        if ($context->actorTierId !== 2 || $this->guard->canView($context, 'all_companies', 'helpdesk')) {
            return '';
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return self::SQL_DENY;
        }

        $hasCompanyCol = $this->pdo !== null && SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'company_id');
        if ($hasCompanyCol) {
            $params[$paramName] = $context->actorCompanyId;
        }

        return $hasCompanyCol ? " AND {$aliasPrefix}`company_id` = {$paramName}" : '';
    }

    /** @param array<string, mixed> $params */
    private function buildCoOwnerPredicate(
        string $columnSql,
        string $paramName,
        string $table,
        PermissionContext $context,
        array &$params
    ): ?string {
        if ($this->pdo === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'co_owners')) {
            return null;
        }

        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver === 'sqlite') {
            $params[$paramName] = (int) $context->actorUserId;
            return "EXISTS (SELECT 1 FROM json_each({$columnSql}) WHERE CAST(value AS INTEGER) = {$paramName})";
        }

        $params[$paramName] = (string) ((int) $context->actorUserId);

        return "JSON_CONTAINS({$columnSql}, {$paramName})";
    }

    /** @param array<string, mixed> $params */
    private function buildAccessibleMailboxSubquery(
        string $emailsTable,
        PermissionContext $context,
        array &$params
    ): ?string {
        $mboxTable = $this->tablePrefix . 'mod_user_mailboxes_records';
        if (
            $this->pdo === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $emailsTable, 'mailbox_id')
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $mboxTable, 'id')
        ) {
            return null;
        }

        $params[':_em_mb_uid'] = $context->actorUserId;
        $mbPreds = ['mb.`owner` = :_em_mb_uid'];
        $coExpr = $this->buildCoOwnerPredicate('mb.`co_owners`', ':_em_mb_co_uid', $mboxTable, $context, $params);
        if ($coExpr !== null) {
            $mbPreds[] = $coExpr;
        }
        if ($this->hasSharedWebmailAccess($context)) {
            $mbPreds[] = 'mb.`is_shared` = 1';
        }

        return "`mailbox_id` IN (SELECT mb.`id` FROM `{$mboxTable}` mb "
            . "WHERE mb.`special_access` = 1 AND (" . implode(' OR ', $mbPreds) . '))';
    }

    /** @return array<string, mixed>|null */
    private function fetchEmailAuthRow(int $emailId): ?array
    {
        if ($this->pdo === null) {
            return null;
        }

        $table = $this->tablePrefix . 'mod_emails_records';
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $selectedCols = $tableCols === []
            ? self::EMAIL_AUTH_COLS
            : array_values(array_filter(
                self::EMAIL_AUTH_COLS,
                static fn(string $col): bool => isset($tableCols[strtolower($col)])
            ));
        if ($selectedCols === []) {
            $selectedCols = ['id'];
        }

        $colList = implode(', ', array_map(static fn(string $col): string => "`{$col}`", $selectedCols));
        $stmt = $this->pdo->prepare("SELECT {$colList} FROM `{$table}` WHERE `id` = :email_id LIMIT 1");
        $stmt->execute([':email_id' => $emailId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $emailRow */
    private function passesHelpdeskRowCheck(
        array $emailRow,
        PermissionContext $context,
        PermissionGuard $activeGuard
    ): bool {
        if ($context->actorTierId !== 2 || $activeGuard->canView($context, 'all_companies', 'helpdesk')) {
            return true;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return false;
        }

        return !array_key_exists('company_id', $emailRow)
            || (int) ($emailRow['company_id'] ?? 0) === $context->actorCompanyId;
    }

    /** @param array<string, mixed> $emailRow */
    private function isEmailAccessibleToActor(
        array $emailRow,
        PermissionContext $context,
        PermissionGuard $activeGuard
    ): bool {
        if (!$context->ownerScopeEnabled || $activeGuard->canTool($context, 'bypass_owner_scope')) {
            return true;
        }
        if (isset($emailRow['special_access']) && (int) $emailRow['special_access'] !== 1) {
            return false;
        }

        $uid = (int) $context->actorUserId;
        $coOwners = JsonArrayHelper::toIntList($emailRow['co_owners'] ?? null);
        $mailboxId = (int) ($emailRow['mailbox_id'] ?? 0);

        return (int) ($emailRow['owner'] ?? 0) === $uid
            || in_array($uid, $coOwners, true)
            || ($mailboxId > 0 && $this->isMailboxAccessibleToActor($mailboxId, $context));
    }

    private function isMailboxAccessibleToActor(int $mailboxId, PermissionContext $context): bool
    {
        $mboxTable = $this->tablePrefix . 'mod_user_mailboxes_records';
        if ($this->pdo === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $mboxTable, 'id')) {
            return false;
        }

        $params = [':_mb_id' => $mailboxId];
        $scope = $this->appendMailboxScope($mboxTable, $context, $params);
        $sql = "SELECT `id` FROM `{$mboxTable}` WHERE `id` = :_mb_id AND `special_access` = 1{$scope} LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    private function hasSharedWebmailAccess(PermissionContext $context): bool
    {
        return $this->guard->canView($context, 'webmail', 'webmail')
            || $this->guard->canView($context, 'emails', 'emails');
    }
}
