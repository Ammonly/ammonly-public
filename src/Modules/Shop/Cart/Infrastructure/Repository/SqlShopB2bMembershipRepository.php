<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerEmailVerificationRepository;
use PDO;

/**
 * Verified B2B corporate membership, approver role, and atomic spend-approval consumption repository.
 *
 * Ensures unverified storefront `vat_id` checkout claims never grant Trade Credit, B2B contract price lists,
 * or company-wide order/invoice/KSeF/ERP/quote visibility.
 */
final readonly class SqlShopB2bMembershipRepository
{
    private const string LIMIT_ONE_SQL = ' LIMIT 1';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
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
        if ($directRow !== null) {
            return $directRow;
        }

        return $this->fetchContactVerifiedCompanyRow($userId, $select, $compAccessSql);
    }

    /** @return array{0: ?int, 1: ?int} */
    public function fetchVerifiedCustomerCompanyPair(int $customerId): array
    {
        $row = $this->fetchVerifiedBuyerCompanyRow($customerId);
        if ($row === null || empty($row['id'])) {
            return [null, null];
        }
        $crmId = isset($row['crm_company_id']) ? (int) $row['crm_company_id'] : null;

        return [(int) $row['id'], $crmId];
    }

    /** @return list<int> */
    public function fetchChildBranchCompanyIds(int $rootCompanyId): array
    {
        $companiesTable = $this->companiesTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $companiesTable);
        if (!isset($cols['parent_company_id'])) {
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
        $isMember = false;
        if ($ctCols !== [] && $normEmail !== '') {
            $verSql = $this->buildContactVerifiedPredicate($ctCols, 'ct') . $this->verifiedUserPredicate();
            $stmt = $this->pdo->prepare(
                'SELECT ct.`id` FROM `' . $this->usersTable() . '` u '
                . $this->joinContactEmailSql()
                . "WHERE u.`id` = :uid AND LOWER(ct.`email`) = :em AND ct.`company_id` = :cid{$verSql}"
                . self::LIMIT_ONE_SQL
            );
            $stmt->execute([':uid' => $userId, ':em' => $normEmail, ':cid' => $companyId]);
            $isMember = $stmt->fetchColumn() !== false;
        }

        return $isMember;
    }

    /** @param list<int> $companyIds */
    public function isCompanyApprover(int $userId, array $companyIds): bool
    {
        if ($userId <= 0 || $companyIds === []) {
            return false;
        }
        if ($this->hasUserLevelApproverFlag($userId)) {
            return true;
        }

        return $this->hasContactLevelApproverFlag($userId, $companyIds);
    }

    public function consumeApprovedCartForCheckout(int $approvalId, int $userId): bool
    {
        $approvalsTable = $this->tablePrefix . 'mod_b2b_cart_approvals_records';
        if (
            $approvalId <= 0
            || $userId <= 0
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

    /** @param array<string, mixed> $compCols */
    private function buildCompanySelectColumns(array $compCols): string
    {
        $wanted = [
            'id', 'crm_company_id', 'credit_limit_gross', 'credit_used_gross',
            'buyer_spend_limit_gross', 'payment_term_days',
        ];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($compCols[$c])));

        return implode(', ', array_map(static fn(string $c): string => 'comp.`' . $c . '`', $present));
    }

    /** @return ?array<string, mixed> */
    private function fetchDirectUserCompanyRow(int $userId, string $select, string $compAccessSql): ?array
    {
        $userVerSql = $this->verifiedUserPredicate() . $this->directB2bVerifiedPredicates();
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM `" . $this->usersTable() . '` u '
            . $this->joinCompanySql() . 'u.`company_id` '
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
            . $this->joinContactEmailSql()
            . $this->joinCompanySql() . 'ct.`company_id` '
            . "WHERE u.`id` = :uid{$verSql}{$ctAccessSql}{$compAccessSql}"
            . self::LIMIT_ONE_SQL
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $ctCols */
    private function buildContactVerifiedPredicate(array $ctCols, string $alias): string
    {
        if (isset($ctCols['is_b2b_verified'])) {
            return " AND {$alias}.`is_b2b_verified` = 1";
        }
        if (isset($ctCols['crm_contact_id'])) {
            return " AND {$alias}.`crm_contact_id` IS NOT NULL";
        }

        return '';
    }

    private function hasDirectUserCompanyLink(int $userId, int $companyId): bool
    {
        $userVerSql = $this->verifiedUserPredicate() . $this->directUserB2bFlagPredicate();
        $compCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->companiesTable());
        $compVerSql = ($this->requiresManualB2bApproval() && isset($compCols['is_verified']))
            ? ' AND comp.`is_verified` = 1'
            : '';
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
        $parts = [];
        if (isset($uCols['is_b2b_approver'])) {
            $parts[] = 'u.`is_b2b_approver` = 1';
        }
        if (isset($uCols['b2b_role'])) {
            $parts[] = "u.`b2b_role` = 'approver'";
        }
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
        $parts = [];
        if (isset($ctCols['is_b2b_approver'])) {
            $parts[] = 'ct.`is_b2b_approver` = 1';
        }
        if (isset($ctCols['b2b_role'])) {
            $parts[] = "ct.`b2b_role` = 'approver'";
        }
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
            'SELECT ct.`id` FROM `' . $this->usersTable() . '` u '
            . $this->joinContactEmailSql()
            . "WHERE u.`id` = :uid AND ct.`company_id` IN ({$inSql}) AND ({$roleSql}){$verSql}"
            . self::LIMIT_ONE_SQL
        );
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }

    private function companiesTable(): string
    {
        return $this->tablePrefix . 'mod_companies_records';
    }

    private function contactsTable(): string
    {
        return $this->tablePrefix . 'mod_contacts_records';
    }

    private function usersTable(): string
    {
        return $this->tablePrefix . 'mod_users_records';
    }

    private function joinCompanySql(): string
    {
        return 'INNER JOIN `' . $this->companiesTable() . '` comp ON comp.`id` = ';
    }

    private function joinContactEmailSql(): string
    {
        return 'INNER JOIN `' . $this->contactsTable() . '` ct ON LOWER(ct.`email`) = LOWER(u.`email`) ';
    }

    private function verifiedUserPredicate(): string
    {
        return SqlShopCustomerEmailVerificationRepository::buildVerifiedUserSqlPredicate(
            $this->pdo,
            'u',
            $this->tablePrefix
        );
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
            'shop.b2b_vat_link_mode',
            $this->pdo,
            $this->tablePrefix,
            'manual_crm_approval'
        );

        return strtolower(trim($mode)) !== 'auto_link_verified_email';
    }
}
