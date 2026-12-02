<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * PDO persistence repository for B2B CRM `#66 Quotes` RFQ, Shareable Carts, corporate branch hierarchies,
 * contract price cascades, cart spend approvals, `#51 Contracts` Blanket Orders, and `#87 Currencies`.
 */
final readonly class SqlShopB2bCommercialRepository
{
    private const string SHOP_QUOTES_TABLE = 's_mod_quotes_records';
    private const string SHOP_CONTRACTS_TABLE = 's_mod_contracts_records';
    private const string SQL_FROM_QUOTES = 'FROM `s_mod_quotes_records` ';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function hasQuotesTable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, self::SHOP_QUOTES_TABLE) !== [];
    }

    /** @param array<string, mixed> $params */
    public function insertShopQuoteRow(array $params): int
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO `' . self::SHOP_QUOTES_TABLE . '` '
            . '(`subject`, `quote_number`, `quote_stage`, `company_id`, `crm_company_id`, `user_id`, `cart_id`, '
            . '`valid_until`, `currency`, `subtotal`, `tax_total`, `grand_total`, `items_json`, `rfq_notes`, '
            . '`special_access`) '
            . "VALUES (:subj, :qno, 'draft', :scmp, :ccmp, :uid, :cart_id, :vu, :cur, "
            . ':sub, :tax, :grand, :items, :notes, 1)'
        );
        $ins->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function fetchCustomerQuotes(int $userId, ?int $shopCompanyId, ?int $crmCompanyId = null): array
    {
        if (!$this->hasQuotesTable() || $userId <= 0) {
            return [];
        }
        $clauses = ['`user_id` = :uid'];
        $params = [':uid' => $userId];
        if ($shopCompanyId !== null && $shopCompanyId > 0) {
            $clauses[] = '`company_id` = :scid';
            $params[':scid'] = $shopCompanyId;
        }
        if ($crmCompanyId !== null && $crmCompanyId > 0) {
            $clauses[] = '`crm_company_id` = :ccid';
            $params[':ccid'] = $crmCompanyId;
        }
        $whereSql = implode(' OR ', $clauses);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_quote_id`, `subject`, `quote_number`, `quote_stage`, `valid_until`, `currency`, '
            . '`subtotal`, `tax_total`, `grand_total`, `created_at` '
            . self::SQL_FROM_QUOTES . "WHERE ({$whereSql}) AND `special_access` = 1 "
            . 'ORDER BY `id` DESC LIMIT 50'
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return ?array<string, mixed> */
    public function fetchQuoteRowById(int $quoteId): ?array
    {
        if (!$this->hasQuotesTable() || $quoteId <= 0) {
            return null;
        }
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_quote_id`, `user_id`, `company_id`, `crm_company_id`, `quote_stage`, '
            . '`valid_until`, `currency`, `items_json`, `rfq_notes` '
            . self::SQL_FROM_QUOTES
            . "WHERE `id` = :id AND `special_access` = 1 AND `quote_stage` IN ('sent', 'approved', 'accepted') "
            . 'AND (`valid_until` IS NULL OR `valid_until` >= :today) LIMIT 1'
        );
        $stmt->execute([':id' => $quoteId, ':today' => $today]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markQuoteAccepted(int $quoteId): void
    {
        $upd = $this->pdo->prepare(
            'UPDATE `' . self::SHOP_QUOTES_TABLE . "` SET `quote_stage` = 'accepted' WHERE `id` = :id"
        );
        $upd->execute([':id' => $quoteId]);
    }

    /** @param array<string, mixed> $params */
    public function insertSharedCartRow(array $params): void
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO `s_mod_shared_carts_records` '
            . '(`selector`, `verifier_hash`, `created_by_user_id`, `is_price_locked`, '
            . '`currency`, `items_json`, `expires_at`) '
            . 'VALUES (:sel, :vh, :uid, :lck, :cur, :items, :exp)'
        );
        $ins->execute($params);
    }

    /** @return ?array<string, mixed> */
    public function fetchActiveSharedCartBySelector(string $selector, string $nowStr): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `verifier_hash`, `is_price_locked`, `currency`, `items_json` '
            . 'FROM `s_mod_shared_carts_records` '
            . 'WHERE `selector` = :sel AND `expires_at` > :now AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':sel' => $selector, ':now' => $nowStr]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return ?array<string, mixed> */
    public function fetchBuyerCompanyRow(int $userId): ?array
    {
        return (new SqlShopB2bMembershipRepository($this->pdo))->fetchVerifiedBuyerCompanyRow($userId);
    }

    /** @return list<int> */
    public function fetchChildBranchCompanyIds(int $rootCompanyId): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_companies_records');
        if (!isset($cols['parent_company_id'])) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `s_mod_companies_records` '
            . 'WHERE `parent_company_id` = :pid AND `special_access` = 1'
        );
        $stmt->execute([':pid' => $rootCompanyId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return ?array<string, mixed> */
    public function fetchContractPriceRow(int $companyId, int $productId, ?int $categoryId): ?array
    {
        if (
            $companyId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_b2b_contract_prices_records') === []
        ) {
            return null;
        }
        $pStmt = $this->pdo->prepare(
            'SELECT `unit_price_net`, `discount_percent` FROM `s_mod_b2b_contract_prices_records` '
            . 'WHERE `company_id` = :cid AND `product_id` = :pid AND `special_access` = 1 LIMIT 1'
        );
        $pStmt->execute([':cid' => $companyId, ':pid' => $productId]);
        $matched = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($matched) && $categoryId !== null && $categoryId > 0) {
            $cStmt = $this->pdo->prepare(
                'SELECT `unit_price_net`, `discount_percent` FROM `s_mod_b2b_contract_prices_records` '
                . 'WHERE `company_id` = :cid AND `category_id` = :cat AND `product_id` IS NULL '
                . 'AND `special_access` = 1 LIMIT 1'
            );
            $cStmt->execute([':cid' => $companyId, ':cat' => $categoryId]);
            $matched = $cStmt->fetch(PDO::FETCH_ASSOC);
        }

        return is_array($matched) ? $matched : null;
    }

    /**
     * @param list<int> $companyIds
     * @return list<array<string, mixed>>
     */
    public function fetchOrdersByCompanyIds(array $companyIds): array
    {
        if ($companyIds === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records') === []) {
            return [];
        }
        [$inSql, $params] = $this->buildInClause($companyIds, 'ord_cid');
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `order_number`, `status`, `payment_status`, `payment_method`, '
            . '`total_net`, `total_gross`, `currency`, `created_at` '
            . "FROM `s_mod_orders_records` WHERE `company_id` IN ({$inSql}) "
            . 'AND `special_access` = 1 ORDER BY `id` DESC LIMIT 40'
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function fetchBlanketContractsByCrmCompanyId(int $crmCompanyId, ?int $shopCompanyId = null): array
    {
        if (
            ($crmCompanyId <= 0 && ($shopCompanyId === null || $shopCompanyId <= 0))
            || SqlTableSchemaHelper::getTableColumns($this->pdo, self::SHOP_CONTRACTS_TABLE) === []
        ) {
            return [];
        }
        $clauses = [];
        $params = [];
        if ($shopCompanyId !== null && $shopCompanyId > 0) {
            $clauses[] = '`company_id` = :scid';
            $params[':scid'] = $shopCompanyId;
        }
        if ($crmCompanyId > 0) {
            $clauses[] = '`crm_company_id` = :ccid';
            $params[':ccid'] = $crmCompanyId;
        }
        $whereSql = implode(' OR ', $clauses);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_contract_id`, `contract_no`, `contract_name`, `contract_type`, `contract_status`, '
            . '`contract_value_net`, `currency`, `payment_terms_days`, `start_date`, `end_date` '
            . 'FROM `' . self::SHOP_CONTRACTS_TABLE . "` WHERE ({$whereSql}) AND `special_access` = 1 "
            . 'ORDER BY `id` DESC LIMIT 20'
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param array<string, mixed> $params */
    public function insertCartApprovalRow(array $params): int
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO `s_mod_b2b_cart_approvals_records` '
            . '(`requester_user_id`, `company_id`, `status`, `total_gross`, `currency`, `items_json`, `note`) '
            . "VALUES (:uid, :cid, 'pending', :tot, :cur, :items, :note)"
        );
        $ins->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function fetchApprovalCompanyId(int $approvalId): int
    {
        $row = $this->fetchApprovalRowById($approvalId);

        return $row !== null ? (int) ($row['company_id'] ?? 0) : 0;
    }

    /** @return ?array<string, mixed> */
    public function fetchApprovalRowById(int $approvalId): ?array
    {
        if (
            $approvalId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_b2b_cart_approvals_records') === []
        ) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `requester_user_id`, `company_id`, `approver_user_id`, `status`, `total_gross`, '
            . '`currency`, `items_json` FROM `s_mod_b2b_cart_approvals_records` '
            . 'WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $approvalId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function consumeCompanyTradeCredit(int $companyId, float $amountGross): bool
    {
        $amt = round(max(0.0, $amountGross), 2);
        if ($companyId <= 0 || $amt <= 0.0) {
            return false;
        }
        $upd = $this->pdo->prepare(
            'UPDATE `s_mod_companies_records` '
            . 'SET `credit_used_gross` = `credit_used_gross` + CAST(:amt AS DECIMAL(15,2)) '
            . 'WHERE `id` = :cid AND `payment_term_days` > 0 '
            . 'AND (`credit_limit_gross` - `credit_used_gross`) >= CAST(:amt2 AS DECIMAL(15,2))'
        );
        $upd->execute([':amt' => $amt, ':cid' => $companyId, ':amt2' => $amt]);

        return $upd->rowCount() === 1;
    }

    public function updateCartApprovalDecision(int $approvalId, int $managerId, string $status, string $nowStr): bool
    {
        $upd = $this->pdo->prepare(
            'UPDATE `s_mod_b2b_cart_approvals_records` '
            . "SET `status` = :st, `approver_user_id` = :mid, `decided_at` = :now "
            . "WHERE `id` = :id AND `status` = 'pending'"
        );
        $upd->execute([':st' => $status, ':mid' => $managerId, ':now' => $nowStr, ':id' => $approvalId]);

        return $upd->rowCount() === 1;
    }

    /**
     * @param list<int> $companyIds
     * @return list<array<string, mixed>>
     */
    public function fetchCompanyApprovals(array $companyIds): array
    {
        if (
            $companyIds === []
            || SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_b2b_cart_approvals_records') === []
        ) {
            return [];
        }
        [$inSql, $params] = $this->buildInClause($companyIds, 'cid');
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `requester_user_id`, `status`, `total_gross`, `currency`, `note`, `created_at` '
            . "FROM `s_mod_b2b_cart_approvals_records` WHERE `company_id` IN ({$inSql}) "
            . 'AND `special_access` = 1 ORDER BY `id` DESC LIMIT 30'
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveCurrencyRows(): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_currencies_records');
        if ($cols === []) {
            return [];
        }
        $baseCol = isset($cols['is_base']) ? ', `is_base`' : ', 0 AS `is_base`';
        $dateCol = isset($cols['effective_date']) ? ', `effective_date`' : ', NULL AS `effective_date`';
        $rateCol = 'NULL AS `rate_table_no`';
        if (isset($cols['rate_table_no'])) {
            $rateCol = '`rate_table_no`';
        } elseif (isset($cols['nbp_table_no'])) {
            $rateCol = '`nbp_table_no` AS `rate_table_no`';
        }
        $orderBy = (isset($cols['is_base']) ? '`is_base` DESC, ' : '')
            . (isset($cols['sort_order']) ? '`sort_order` ASC, `id` ASC' : '`id` ASC');
        $stmt = $this->pdo->query(
            "SELECT `code`, `symbol`, `exchange_rate`, {$rateCol}{$baseCol}{$dateCol} FROM `s_mod_currencies_records` "
            . "WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY {$orderBy}"
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /**
     * @param list<int> $ids
     * @return array{0: string, 1: array<string, int>}
     */
    private function buildInClause(array $ids, string $prefix): array
    {
        $placeholders = [];
        $params = [];
        foreach ($ids as $idx => $id) {
            $ph = ':' . $prefix . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $id;
        }

        return [implode(', ', $placeholders), $params];
    }
}
