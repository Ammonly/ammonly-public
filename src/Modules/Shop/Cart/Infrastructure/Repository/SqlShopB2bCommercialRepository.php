<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * PDO persistence repository for B2B CRM `#66 Quotes` RFQ, Shareable Carts, corporate branch hierarchies,
 * contract price cascades, cart spend approvals, `#51 Contracts` Blanket Orders, and `#87 Currencies`.
 */
final readonly class SqlShopB2bCommercialRepository
{
    private string $tablePrefix;

    private const string SQL_UPDATE_OPEN = 'UPDATE `';

    public function __construct(private PDO $pdo, ?string $tablePrefix = null)
    {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    public function hasQuotesTable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->quotesTable()) !== [];
    }

    /** @param array<string, mixed> $params */
    public function insertShopQuoteRow(array $params): int
    {
        $ins = $this->pdo->prepare(
            'INSERT INTO `' . $this->quotesTable() . '` '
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
            'SELECT `id`, `crm_quote_id`, `subject`, `quote_number`, `quote_stage`, `order_id`, `ordered_at`, '
            . '`valid_until`, `currency`, `subtotal`, `tax_total`, `grand_total`, `created_at` '
            . $this->fromQuotesSql() . "WHERE ({$whereSql}) AND `special_access` = 1 "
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
            'SELECT `id`, `crm_quote_id`, `user_id`, `company_id`, `crm_company_id`, `quote_stage`, `order_id`, '
            . '`valid_until`, `currency`, `items_json`, `rfq_notes` '
            . $this->fromQuotesSql()
            . "WHERE `id` = :id AND `special_access` = 1 AND `quote_stage` IN ('sent', 'approved', 'accepted') "
            . 'AND `order_id` IS NULL AND (`valid_until` IS NULL OR `valid_until` >= :today) LIMIT 1'
        );
        $stmt->execute([':id' => $quoteId, ':today' => $today]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markQuoteAccepted(int $quoteId): bool
    {
        $upd = $this->pdo->prepare(
            self::SQL_UPDATE_OPEN . $this->quotesTable() . "` SET `quote_stage` = 'accepted' "
            . "WHERE `id` = :id AND `special_access` = 1 AND `quote_stage` <> 'ordered' AND `order_id` IS NULL"
        );
        $upd->execute([':id' => $quoteId]);

        return $upd->rowCount() === 1;
    }

    public function consumeQuoteForOrder(int $quoteId, int $orderId, string $orderedAt): bool
    {
        if ($quoteId <= 0 || $orderId <= 0 || !$this->hasQuotesTable()) {
            return false;
        }
        $today = (new \DateTimeImmutable())->format('Y-m-d');
        $upd = $this->pdo->prepare(
            self::SQL_UPDATE_OPEN . $this->quotesTable() . "` SET `quote_stage` = 'ordered', "
            . '`order_id` = :oid, `ordered_at` = :oat '
            . "WHERE `id` = :id AND `special_access` = 1 AND `quote_stage` = 'accepted' "
            . 'AND `order_id` IS NULL AND (`valid_until` IS NULL OR `valid_until` >= :today)'
        );
        $upd->execute([':oid' => $orderId, ':oat' => $orderedAt, ':id' => $quoteId, ':today' => $today]);

        return $upd->rowCount() === 1;
    }

    public function consumeLockedSharedCart(string $selector): bool
    {
        $tbl = $this->tablePrefix . 'mod_shared_carts_records';
        if ($selector === '' || SqlTableSchemaHelper::getTableColumns($this->pdo, $tbl) === []) {
            return false;
        }
        $upd = $this->pdo->prepare(
            self::SQL_UPDATE_OPEN . $tbl . '` SET `special_access` = 0 '
            . 'WHERE `selector` = :sel AND `is_price_locked` = 1 AND `special_access` = 1'
        );
        $upd->execute([':sel' => $selector]);

        return $upd->rowCount() === 1;
    }

    /** @param array<string, mixed> $params */
    public function insertSharedCartRow(array $params): void
    {
        $ins = $this->pdo->prepare(
            "INSERT INTO `{$this->tablePrefix}mod_shared_carts_records` "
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
            . "FROM `{$this->tablePrefix}mod_shared_carts_records` "
            . 'WHERE `selector` = :sel AND `expires_at` > :now AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':sel' => $selector, ':now' => $nowStr]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return ?array<string, mixed> */
    public function fetchBuyerCompanyRow(int $userId): ?array
    {
        return (new SqlShopB2bMembershipRepository($this->pdo, $this->tablePrefix))
            ->fetchVerifiedBuyerCompanyRow($userId);
    }

    /** @return list<int> */
    public function fetchChildBranchCompanyIds(int $rootCompanyId): array
    {
        return (new SqlShopB2bMembershipRepository($this->pdo, $this->tablePrefix))
            ->fetchChildBranchCompanyIds($rootCompanyId);
    }

    /** @return ?array<string, mixed> */
    public function fetchContractPriceRow(int $companyId, int $productId, ?int $categoryId): ?array
    {
        $pricesTable = $this->tablePrefix . 'mod_b2b_contract_prices_records';
        if ($companyId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $pricesTable) === []) {
            return null;
        }
        $pStmt = $this->pdo->prepare(
            "SELECT `unit_price_net`, `discount_percent` FROM `{$pricesTable}` "
            . 'WHERE `company_id` = :cid AND `product_id` = :pid AND `special_access` = 1 LIMIT 1'
        );
        $pStmt->execute([':cid' => $companyId, ':pid' => $productId]);
        $matched = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($matched) && $categoryId !== null && $categoryId > 0) {
            $cStmt = $this->pdo->prepare(
                "SELECT `unit_price_net`, `discount_percent` FROM `{$pricesTable}` "
                . 'WHERE `company_id` = :cid AND `category_id` = :cat AND `product_id` IS NULL '
                . 'AND `special_access` = 1 LIMIT 1'
            );
            $cStmt->execute([':cid' => $companyId, ':cat' => $categoryId]);
            $matched = $cStmt->fetch(PDO::FETCH_ASSOC);
        }

        return is_array($matched) ? $matched : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchOrdersByCompanyIds(array $companyIds): array
    {
        $ordersTable = $this->tablePrefix . 'mod_orders_records';
        if ($companyIds === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable) === []) {
            return [];
        }
        [$inSql, $params] = $this->buildInClause($companyIds, 'ord_cid');
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `order_number`, `status`, `payment_status`, `payment_method`, '
            . "`total_net`, `total_gross`, `currency`, `created_at` FROM `{$ordersTable}` "
            . "WHERE `company_id` IN ({$inSql}) AND `special_access` = 1 ORDER BY `id` DESC LIMIT 40"
        );
        $stmt->execute($params);
        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function fetchBlanketContractsByCrmCompanyId(int $crmCompanyId, ?int $shopCompanyId = null): array
    {
        $contractsTable = $this->tablePrefix . 'mod_contracts_records';
        if (
            ($crmCompanyId <= 0 && ($shopCompanyId === null || $shopCompanyId <= 0))
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $contractsTable) === []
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
            . "FROM `{$contractsTable}` WHERE ({$whereSql}) AND `special_access` = 1 "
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
            'INSERT INTO `' . $this->approvalsTable() . '` '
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
        $approvalsTable = $this->approvalsTable();
        if ($approvalId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $approvalsTable) === []) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `requester_user_id`, `company_id`, `approver_user_id`, `status`, `total_gross`, '
            . "`currency`, `items_json` FROM `{$approvalsTable}` "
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
            "UPDATE `{$this->tablePrefix}mod_companies_records` "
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
            'UPDATE `' . $this->approvalsTable() . '` '
            . 'SET `status` = :st, `approver_user_id` = :mid, `decided_at` = :now '
            . "WHERE `id` = :id AND `status` = 'pending'"
        );
        $upd->execute([':st' => $status, ':mid' => $managerId, ':now' => $nowStr, ':id' => $approvalId]);

        return $upd->rowCount() === 1;
    }

    /** @return list<array<string, mixed>> */
    public function fetchCompanyApprovals(array $companyIds): array
    {
        $approvalsTable = $this->approvalsTable();
        if ($companyIds === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $approvalsTable) === []) {
            return [];
        }
        [$inSql, $params] = $this->buildInClause($companyIds, 'cid');
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `requester_user_id`, `status`, `total_gross`, `currency`, `note`, `created_at` '
            . "FROM `{$approvalsTable}` WHERE `company_id` IN ({$inSql}) AND `special_access` = 1 "
            . 'ORDER BY `id` DESC LIMIT 30'
        );
        $stmt->execute($params);
        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveCurrencyRows(): array
    {
        $currenciesTable = $this->tablePrefix . 'mod_currencies_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $currenciesTable);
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
            "SELECT `code`, `symbol`, `exchange_rate`, {$rateCol}{$baseCol}{$dateCol} "
            . "FROM `{$currenciesTable}` "
            . "WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY {$orderBy}"
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    private function quotesTable(): string { return $this->tablePrefix . 'mod_quotes_records'; }
    private function fromQuotesSql(): string { return 'FROM `' . $this->quotesTable() . '` '; }
    private function approvalsTable(): string { return $this->tablePrefix . 'mod_b2b_cart_approvals_records'; }

    /** @param list<int> $ids @return array{0: string, 1: array<string, int>} */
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
