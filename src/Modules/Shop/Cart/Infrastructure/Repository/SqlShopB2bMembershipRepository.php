<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Verified B2B corporate membership, approver role, and atomic spend-approval consumption repository.
 *
 * Ensures unverified storefront `vat_id` checkout claims never grant Trade Credit, B2B contract price lists,
 * or company-wide order/invoice/KSeF/ERP/quote visibility.
 */
final readonly class SqlShopB2bMembershipRepository
{
    private const string COMPANIES_TABLE = 's_mod_companies_records';
    private const string CONTACTS_TABLE = 's_mod_contacts_records';
    private const string USERS_TABLE = 's_mod_users_records';
    private const string APPROVALS_TABLE = 's_mod_b2b_cart_approvals_records';
    private const string LIMIT_ONE_SQL = ' LIMIT 1';
    private const string JOIN_COMPANY_SQL =
        'INNER JOIN `' . self::COMPANIES_TABLE . '` comp ON comp.`id` = ';
    private const string JOIN_CONTACT_EMAIL_SQL =
        'INNER JOIN `' . self::CONTACTS_TABLE . '` ct ON LOWER(ct.`email`) = LOWER(u.`email`) ';

    public function __construct(
        private PDO $pdo
    ) {
    }

    /** @return ?array<string, mixed> */
    public function fetchVerifiedBuyerCompanyRow(int $userId): ?array
    {
        $compCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::COMPANIES_TABLE);
        $userCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::USERS_TABLE);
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

    public function isVerifiedCompanyMember(?int $userId, string $email, int $companyId): bool
    {
        $normEmail = strtolower(trim($email));
        if ($userId === null || $userId <= 0 || $companyId <= 0) {
            return false;
        }
        $userCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::USERS_TABLE);
        if (isset($userCols['company_id']) && $this->hasDirectUserCompanyLink($userId, $companyId)) {
            return true;
        }
        $ctCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::CONTACTS_TABLE);
        $isMember = false;
        if ($ctCols !== [] && $normEmail !== '') {
            $verSql = $this->buildContactVerifiedPredicate($ctCols, 'ct');
            $stmt = $this->pdo->prepare(
                'SELECT ct.`id` FROM `' . self::USERS_TABLE . '` u '
                . self::JOIN_CONTACT_EMAIL_SQL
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
        if (
            $approvalId <= 0
            || $userId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, self::APPROVALS_TABLE) === []
        ) {
            return false;
        }
        $upd = $this->pdo->prepare(
            'UPDATE `' . self::APPROVALS_TABLE . "` SET `status` = 'consumed' "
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
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM `" . self::USERS_TABLE . '` u '
            . self::JOIN_COMPANY_SQL . 'u.`company_id` '
            . "WHERE u.`id` = :uid AND u.`company_id` IS NOT NULL AND u.`company_id` > 0{$compAccessSql}"
            . self::LIMIT_ONE_SQL
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return ?array<string, mixed> */
    private function fetchContactVerifiedCompanyRow(int $userId, string $select, string $compAccessSql): ?array
    {
        $ctCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::CONTACTS_TABLE);
        if ($ctCols === []) {
            return null;
        }
        $verSql = $this->buildContactVerifiedPredicate($ctCols, 'ct');
        $ctAccessSql = isset($ctCols['special_access']) ? ' AND ct.`special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM `" . self::USERS_TABLE . '` u '
            . self::JOIN_CONTACT_EMAIL_SQL
            . self::JOIN_COMPANY_SQL . 'ct.`company_id` '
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
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `' . self::USERS_TABLE . '` WHERE `id` = :uid AND `company_id` = :cid'
            . self::LIMIT_ONE_SQL
        );
        $stmt->execute([':uid' => $userId, ':cid' => $companyId]);

        return $stmt->fetchColumn() !== false;
    }

    private function hasUserLevelApproverFlag(int $userId): bool
    {
        $uCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::USERS_TABLE);
        $parts = [];
        if (isset($uCols['is_b2b_approver'])) {
            $parts[] = '`is_b2b_approver` = 1';
        }
        if (isset($uCols['b2b_role'])) {
            $parts[] = "`b2b_role` = 'approver'";
        }
        if ($parts === []) {
            return false;
        }
        $whereRole = implode(' OR ', $parts);
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `' . self::USERS_TABLE . "` WHERE `id` = :uid AND ({$whereRole})" . self::LIMIT_ONE_SQL
        );
        $stmt->execute([':uid' => $userId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param list<int> $companyIds */
    private function hasContactLevelApproverFlag(int $userId, array $companyIds): bool
    {
        $ctCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::CONTACTS_TABLE);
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
        $verSql = $this->buildContactVerifiedPredicate($ctCols, 'ct');
        $stmt = $this->pdo->prepare(
            'SELECT ct.`id` FROM `' . self::USERS_TABLE . '` u '
            . self::JOIN_CONTACT_EMAIL_SQL
            . "WHERE u.`id` = :uid AND ct.`company_id` IN ({$inSql}) AND ({$roleSql}){$verSql}"
            . self::LIMIT_ONE_SQL
        );
        $stmt->execute($params);

        return $stmt->fetchColumn() !== false;
    }
}
