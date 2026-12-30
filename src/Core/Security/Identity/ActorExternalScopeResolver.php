<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Identity;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Centralized multi-tier resolver for verified B2B corporate memberships (direct user link,
 * verified contacts, active `'ready'` session leases, child branches), approver roles,
 * and atomic cart approval consumption across ANY tier (`t1_..tN_`).
 */
final readonly class ActorExternalScopeResolver
{
    private const string LIMIT_ONE_SQL = ' LIMIT 1';
    private const string SQL_INNER_JOIN = 'INNER JOIN `';
    private AppTier $tier;
    private string $tablePrefix;

    public function __construct(private PDO $pdo, AppTier|string|null $tierOrPrefix = null)
    {
        $this->tier = $tierOrPrefix instanceof AppTier ? $tierOrPrefix : ActiveTierContext::tier($tierOrPrefix);
        $this->tablePrefix = $tierOrPrefix instanceof AppTier
            ? $tierOrPrefix->prefix()
            : ActiveTierContext::prefix($tierOrPrefix, $this->tier);
    }

    public function resolveForPermissionContext(PermissionContext $context): ActorExternalScope
    {
        if (!$context->isAuthenticated()) {
            return ActorExternalScope::guest($this->tier);
        }
        $isOperator = $context->isSuperuser || $context->actorStructureIds !== [];

        return $this->resolveForUserId($context->actorUserId, (string) ($context->actorEmail ?? ''), $isOperator);
    }

    public function resolveForUserId(
        int $userId, string $knownEmail = '', bool $isInternalOperator = false
    ): ActorExternalScope {
        if ($userId <= 0) { return ActorExternalScope::guest($this->tier); }
        $email = $knownEmail !== '' ? strtolower(trim($knownEmail)) : $this->fetchUserEmail($userId);
        $verified = $isInternalOperator
            || ActorEmailVerificationInspector::isEmailVerified($this->pdo, $userId, $this->tablePrefix);
        $cids = $verified ? $this->fetchVerifiedCompanyIds($userId) : [];

        return new ActorExternalScope(
            $userId, $this->tier, $email, $verified, $cids, $cids[0] ?? null,
            $cids !== [] && $this->isCompanyApprover($userId, $cids), $isInternalOperator
        );
    }

    /** @return ?array<string, mixed> */
    public function fetchVerifiedBuyerCompanyRow(int $userId): ?array
    {
        $compCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->companiesTable());
        $userCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->usersTable());
        if ($userId <= 0 || $compCols === [] || $userCols === []) {
            return null;
        }
        $select = $this->buildCompanySelectColumns($compCols);
        $compAccessSql = isset($compCols['special_access']) ? ' AND comp.`special_access` = 1' : '';
        $directRow = isset($userCols['company_id'])
            ? $this->fetchDirectUserCompanyRow($userId, $select, $compAccessSql)
            : null;

        return $directRow ?? $this->fetchContactVerifiedCompanyRow($userId, $select, $compAccessSql);
    }

    public function fetchVerifiedCompanyId(int $userId): ?int
    {
        $row = $this->fetchVerifiedBuyerCompanyRow($userId);

        return ($row !== null && !empty($row['id'])) ? (int) $row['id'] : null;
    }

    /** @return list<int> */
    public function fetchVerifiedCompanyIds(int $userId): array
    {
        $compCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->companiesTable());
        $userCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->usersTable());
        if ($userId <= 0 || $compCols === [] || $userCols === []) {
            return [];
        }
        $compAccessSql = isset($compCols['special_access']) ? ' AND comp.`special_access` = 1' : '';
        $direct = isset($userCols['company_id'])
            ? $this->fetchDirectUserCompanyRow($userId, 'comp.`id`', $compAccessSql)
            : null;
        $ids = [
            ...(($direct !== null && !empty($direct['id'])) ? [(int) $direct['id']] : []),
            ...$this->fetchAllContactVerifiedCompanyIds($userId, $compAccessSql),
            ...$this->fetchLeaseVerifiedCompanyIds($userId, $compAccessSql),
        ];
        $roots = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        foreach ($roots as $rootId) {
            $roots = [...$roots, ...$this->fetchChildBranchCompanyIds($rootId)];
        }

        return array_values(array_unique(array_filter($roots, static fn(int $id): bool => $id > 0)));
    }

    /** @return list<int> */
    public function fetchChildBranchCompanyIds(int $rootCompanyId): array
    {
        $companiesTable = $this->companiesTable();
        if (!isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $companiesTable)['parent_company_id'])) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$companiesTable}` WHERE `parent_company_id` = :pid AND `special_access` = 1"
        );
        $stmt->execute([':pid' => $rootCompanyId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function isVerifiedCompanyMember(?int $userId, string $email, int $companyId): bool
    {
        $normEmail = strtolower(trim($email));
        if ($userId === null || $userId <= 0 || $companyId <= 0) {
            return false;
        }
        $userCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->usersTable());
        if (isset($userCols['company_id']) && $this->hasDirectUserCompanyLink($userId, $companyId)) {
            return true;
        }
        $ctCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->contactsTable());
        $matched = false;
        if ($ctCols !== [] && $normEmail !== '') {
            $verSql = $this->buildContactVerifiedPredicate($ctCols, 'ct') . $this->verifiedUserPredicate();
            $stmt = $this->pdo->prepare(
                'SELECT ct.`id` FROM `' . $this->usersTable() . '` u ' . $this->joinContactEmailSql()
                . "WHERE u.`id` = :uid AND LOWER(ct.`email`) = :em AND ct.`company_id` = :cid{$verSql}"
                . self::LIMIT_ONE_SQL
            );
            $stmt->execute([':uid' => $userId, ':em' => $normEmail, ':cid' => $companyId]);
            $matched = $stmt->fetchColumn() !== false;
        }

        return $matched;
    }

    /** @param list<int> $companyIds */
    public function isCompanyApprover(int $userId, array $companyIds): bool
    {
        if ($userId <= 0 || $companyIds === []) {
            return false;
        }

        return $this->hasUserLevelApproverFlag($userId) || $this->hasContactLevelApproverFlag($userId, $companyIds);
    }

    public function consumeApprovedCartForCheckout(int $approvalId, int $userId): bool
    {
        $approvalsTable = $this->tablePrefix . 'mod_b2b_cart_approvals_records';
        if ($approvalId <= 0 || $userId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $approvalsTable) === []
        ) {
            return false;
        }
        $upd = $this->pdo->prepare(
            "UPDATE `{$approvalsTable}` SET `status` = 'consumed' "
            . "WHERE `id` = :id AND `requester_user_id` = :uid AND `status` = 'approved'"
        );
        $upd->execute([':id' => $approvalId, ':uid' => $userId]);

        return $upd->rowCount() === 1;
    }

    private function fetchUserEmail(int $userId): string
    {
        $uTable = $this->usersTable();
        if (!isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $uTable)['email'])) {
            return '';
        }
        $stmt = $this->pdo->prepare("SELECT `email` FROM `{$uTable}` WHERE `id` = :uid LIMIT 1");
        $stmt->execute([':uid' => $userId]);

        return strtolower(trim((string) ($stmt->fetchColumn() ?: '')));
    }

    /** @param array<string, mixed> $compCols */
    private function buildCompanySelectColumns(array $compCols): string
    {
        $wanted = ['id', 'credit_limit_gross', 'credit_used_gross', 'buyer_spend_limit_gross', 'payment_term_days'];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($compCols[$c])));

        return implode(', ', array_map(static fn(string $c): string => 'comp.`' . $c . '`', $present));
    }

    /** @return ?array<string, mixed> */
    private function fetchDirectUserCompanyRow(int $userId, string $select, string $compAccessSql): ?array
    {
        $userVerSql = $this->verifiedUserPredicate() . $this->directB2bVerifiedPredicates();
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM `" . $this->usersTable() . '` u ' . $this->joinCompanySql() . 'u.`company_id` '
            . "WHERE u.`id` = :uid AND u.`company_id` IS NOT NULL AND u.`company_id` > 0{$userVerSql}{$compAccessSql}"
            . self::LIMIT_ONE_SQL
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return ?array<string, mixed> */
    private function fetchContactVerifiedCompanyRow(int $userId, string $select, string $compAccessSql): ?array
    {
        $ctCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->contactsTable());
        if ($ctCols === []) {
            return null;
        }
        $verSql = $this->buildContactVerifiedPredicate($ctCols, 'ct') . $this->verifiedUserPredicate();
        $ctAccessSql = isset($ctCols['special_access']) ? ' AND ct.`special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM `" . $this->usersTable() . '` u '
            . $this->joinContactEmailSql() . $this->joinCompanySql() . 'ct.`company_id` '
            . "WHERE u.`id` = :uid{$verSql}{$ctAccessSql}{$compAccessSql}" . self::LIMIT_ONE_SQL
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<int> */
    private function fetchAllContactVerifiedCompanyIds(int $userId, string $compAccessSql): array
    {
        $ctCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->contactsTable());
        if ($ctCols === []) {
            return [];
        }
        $verSql = $this->buildContactVerifiedPredicate($ctCols, 'ct') . $this->verifiedUserPredicate();
        $ctAccessSql = isset($ctCols['special_access']) ? ' AND ct.`special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT comp.`id` FROM `' . $this->usersTable() . '` u '
            . $this->joinContactEmailSql() . $this->joinCompanySql() . 'ct.`company_id` '
            . "WHERE u.`id` = :uid{$verSql}{$ctAccessSql}{$compAccessSql}"
        );
        $stmt->execute([':uid' => $userId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<int> */
    private function fetchLeaseVerifiedCompanyIds(int $userId, string $compAccessSql): array
    {
        $leasesTable = $this->tablePrefix . 'core_ephemeral_leases';
        $recsTable = $this->tablePrefix . 'core_ephemeral_lease_records';
        $ready = SqlTableSchemaHelper::tableExists($this->pdo, $leasesTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $recsTable);
        if (!$ready) {
            return [];
        }
        $userVerSql = $this->verifiedUserPredicate() . $this->directB2bVerifiedPredicates();
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT comp.`id` FROM `' . $this->companiesTable() . '` comp '
            . self::SQL_INNER_JOIN . $this->usersTable() . '` u ON u.`id` = :uid '
            . "WHERE 1 = 1{$userVerSql}{$compAccessSql} AND EXISTS ("
            . "SELECT 1 FROM `{$recsTable}` lr " . self::SQL_INNER_JOIN . "{$leasesTable}` l "
            . "ON l.`lease_uuid` = lr.`lease_uuid` WHERE lr.`module_name` = 'companies' "
            . "AND lr.`record_id` = comp.`id` AND l.`actor_id` = :uid_lease AND l.`status` = 'ready' "
            . 'AND l.`special_access` = 1 AND l.`expires_at` > :now_l AND lr.`expires_at` > :now_lr)'
        );
        $now = gmdate('Y-m-d H:i:s.u');
        $stmt->execute([':uid' => $userId, ':uid_lease' => $userId, ':now_l' => $now, ':now_lr' => $now]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @param array<string, mixed> $ctCols */
    private function buildContactVerifiedPredicate(array $ctCols, string $alias): string
    {
        return isset($ctCols['is_b2b_verified']) ? " AND {$alias}.`is_b2b_verified` = 1" : '';
    }

    private function hasDirectUserCompanyLink(int $userId, int $companyId): bool
    {
        $userVerSql = $this->verifiedUserPredicate() . $this->directUserB2bFlagPredicate();
        $compCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->companiesTable());
        $compVerSql = ($this->requiresManualB2bApproval() && isset($compCols['is_verified']))
            ? ' AND comp.`is_verified` = 1' : '';
        $joinSql = $compVerSql !== '' ? ' ' . $this->joinCompanySql() . 'u.`company_id` ' : ' ';
        $stmt = $this->pdo->prepare(
            'SELECT u.`id` FROM `' . $this->usersTable() . '` u' . $joinSql
            . "WHERE u.`id` = :uid AND u.`company_id` = :cid{$userVerSql}{$compVerSql}" . self::LIMIT_ONE_SQL
        );
        $stmt->execute([':uid' => $userId, ':cid' => $companyId]);

        return $stmt->fetchColumn() !== false;
    }

    private function hasUserLevelApproverFlag(int $userId): bool
    {
        $uCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->usersTable());
        $parts = array_values(array_filter([
            isset($uCols['is_b2b_approver']) ? 'u.`is_b2b_approver` = 1' : '',
            isset($uCols['b2b_role']) ? "u.`b2b_role` = 'approver'" : '',
        ]));
        if ($parts === []) {
            return false;
        }
        $whereRole = implode(' OR ', $parts);
        $userVerSql = $this->verifiedUserPredicate() . $this->directUserB2bFlagPredicate();
        $stmt = $this->pdo->prepare(
            'SELECT u.`id` FROM `' . $this->usersTable() . "` u WHERE u.`id` = :uid AND ({$whereRole}){$userVerSql}"
            . self::LIMIT_ONE_SQL
        );
        $stmt->execute([':uid' => $userId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param list<int> $companyIds */
    private function hasContactLevelApproverFlag(int $userId, array $companyIds): bool
    {
        $ctCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->contactsTable());
        $parts = array_values(array_filter([
            isset($ctCols['is_b2b_approver']) ? 'ct.`is_b2b_approver` = 1' : '',
            isset($ctCols['b2b_role']) ? "ct.`b2b_role` = 'approver'" : '',
        ]));
        if ($parts === []) {
            return false;
        }
        $phs = [];
        $params = [':uid' => $userId];
        foreach ($companyIds as $idx => $cid) {
            $ph = ':cid' . $idx;
            $phs[] = $ph;
            $params[$ph] = $cid;
        }
        $inSql = implode(', ', $phs);
        $roleSql = implode(' OR ', $parts);
        $verSql = $this->buildContactVerifiedPredicate($ctCols, 'ct') . $this->verifiedUserPredicate();
        $stmt = $this->pdo->prepare(
            'SELECT ct.`id` FROM `' . $this->usersTable() . '` u ' . $this->joinContactEmailSql()
            . "WHERE u.`id` = :uid AND ct.`company_id` IN ({$inSql}) AND ({$roleSql}){$verSql}" . self::LIMIT_ONE_SQL
        );
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    private function companiesTable(): string { return $this->tablePrefix . 'mod_companies_records'; }
    private function contactsTable(): string { return $this->tablePrefix . 'mod_contacts_records'; }
    private function usersTable(): string { return $this->tablePrefix . 'mod_users_records'; }
    private function joinCompanySql(): string
    {
        return self::SQL_INNER_JOIN . $this->companiesTable() . '` comp ON comp.`id` = ';
    }
    private function joinContactEmailSql(): string
    {
        return self::SQL_INNER_JOIN . $this->contactsTable() . '` ct ON LOWER(ct.`email`) = LOWER(u.`email`) ';
    }
    private function verifiedUserPredicate(): string
    {
        return ActorEmailVerificationInspector::buildVerifiedUserSqlPredicate($this->pdo, 'u', $this->tablePrefix);
    }

    private function directB2bVerifiedPredicates(): string
    {
        if (!$this->requiresManualB2bApproval()) {
            return '';
        }
        $compCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->companiesTable());

        return $this->directUserB2bFlagPredicate()
            . (isset($compCols['is_verified']) ? ' AND comp.`is_verified` = 1' : '');
    }

    private function directUserB2bFlagPredicate(): string
    {
        if (!$this->requiresManualB2bApproval()) {
            return '';
        }
        $uCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->usersTable());

        return isset($uCols['b2b_membership_verified']) ? ' AND u.`b2b_membership_verified` = 1' : '';
    }

    private function requiresManualB2bApproval(): bool
    {
        $mode = RuntimeSettingResolver::getString(
            'cms.b2b_vat_link_mode', $this->pdo, $this->tablePrefix, 'manual_workspace_approval'
        );

        return strtolower(trim($mode)) !== 'auto_link_verified_email';
    }
}
