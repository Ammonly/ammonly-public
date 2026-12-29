<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Query\Clause\Filter\RecordsTableCoOwnerPredicate;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionActivityRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionActivityRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use PDO;

/**
 * Enforces BOLA, mailbox ownership/sharing, and Helpdesk tenant isolation for record-email operations.
 */
final readonly class RecordEmailAccessPolicy
{
    private const string SQL_DENY = ' AND 1 = 0';
    private ?PDO $pdo;
    private ?EngineRecordCompanionActivityRepositoryInterface $repository;
    private ?PermissionGuard $guard;

    public function __construct(
        PDO|EngineRecordCompanionActivityRepositoryInterface|null $pdo,
        private string $tablePrefix,
        ?PermissionGuard $guard = null,
        ?EngineRecordCompanionActivityRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        if ($repository !== null) {
            $this->repository = $repository;
        } elseif ($pdo instanceof EngineRecordCompanionActivityRepositoryInterface) {
            $this->repository = $pdo;
        } else {
            $this->repository = $this->pdo !== null
                ? new SqlEngineRecordCompanionActivityRepository($this->pdo)
                : null;
        }
        $this->guard = $guard ?? ($this->pdo !== null ? new PermissionGuard(
            new SqlAccessRepository($this->pdo, tablePrefix: $this->tablePrefix),
            new SqlProfilePermissionRepository($this->pdo, tablePrefix: $this->tablePrefix),
        ) : null);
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
            || $this->guard?->canTool($context, 'bypass_owner_scope') === true
        ) {
            return $companySql;
        }

        $params[':_mbox_uid'] = $context->actorUserId;
        $predicates = ['`owner` = :_mbox_uid'];
        $coExpr = $this->buildCoOwnerPredicate($mailboxTable, "`{$mailboxTable}`.`id`", '_mbox_co', $context, $params);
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
            || $this->guard?->canTool($context, 'bypass_owner_scope') === true
        ) {
            return $companySql;
        }

        $params[':_em_uid'] = $context->actorUserId;
        $predicates = ['`owner` = :_em_uid'];
        $coExpr = $this->buildCoOwnerPredicate($emailsTable, "`{$emailsTable}`.`id`", '_em_co', $context, $params);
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
        $activeGuard = $guardOverride ?? $this->guard;
        if ($activeGuard === null || $context === null || !$context->isAuthenticated()) {
            return false;
        }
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
        $activeGuard = $guardOverride ?? $this->guard;
        if (
            $activeGuard === null
            || $this->pdo === null
            || $context === null
            || !$context->isAuthenticated()
            || $recordId <= 0
        ) {
            return false;
        }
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
        $row = (new RecordSecurityRowReader())->fetch($this->pdo, $targetTable, $recordId);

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
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $this->guard?->canView($context, 'all_companies', 'helpdesk') === true
        ) {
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
        string $table,
        string $recordIdSql,
        string $paramKey,
        PermissionContext $context,
        array &$params
    ): ?string {
        return $this->pdo === null || !SqlIdentifierValidator::isValid($table)
            ? null
            : (new RecordsTableCoOwnerPredicate($this->pdo))
                ->build($table, $recordIdSql, $paramKey, $context->actorUserId, $params);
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
        $coExpr = $this->buildCoOwnerPredicate($mboxTable, 'mb.`id`', '_em_mb_co', $context, $params);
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
        return $this->pdo === null ? null : (new RecordSecurityRowReader())->fetch(
            $this->pdo,
            $this->tablePrefix . 'mod_emails_records',
            $emailId,
            ['mailbox_id']
        );
    }

    /** @param array<string, mixed> $emailRow */
    private function passesHelpdeskRowCheck(
        array $emailRow,
        PermissionContext $context,
        PermissionGuard $activeGuard
    ): bool {
        if (
            !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $activeGuard->canView($context, 'all_companies', 'helpdesk')
        ) {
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
        $coOwners = RecordCapabilityEvaluator::extractCoOwnerNamespaces($emailRow['co_owners'] ?? null);
        $mailboxId = (int) ($emailRow['mailbox_id'] ?? 0);

        return (int) ($emailRow['owner'] ?? 0) === $uid
            || in_array($uid, $coOwners['users'], true)
            || array_intersect($context->actorStructureIds, $coOwners['structures']) !== []
            || ($mailboxId > 0 && $this->isMailboxAccessibleToActor($mailboxId, $context));
    }

    private function isMailboxAccessibleToActor(int $mailboxId, PermissionContext $context): bool
    {
        $mboxTable = $this->tablePrefix . 'mod_user_mailboxes_records';
        if (
            $this->pdo === null
            || $this->repository === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $mboxTable, 'id')
        ) {
            return false;
        }

        $params = [];
        $scope = $this->appendMailboxScope($mboxTable, $context, $params);

        return $this->repository->isScopedMailboxAccessible($mboxTable, $mailboxId, $scope, $params);
    }

    private function hasSharedWebmailAccess(PermissionContext $context): bool
    {
        return $this->guard !== null && (
            $this->guard->canView($context, 'webmail', 'webmail')
            || $this->guard->canView($context, 'emails', 'emails')
        );
    }
}
