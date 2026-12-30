<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Vault\Infrastructure\Repository\OnDemandLeaseSqlClauseBuilder;
use App\Core\Commerce\Checkout\Infrastructure\Repository\SqlTierCheckoutLogisticsRepository;
use App\Core\Portal\Account\Domain\Repository\CmsOrderKsefInvoiceRepositoryInterface;
use App\Core\Tier\Application\Service\ActiveTierContext;
use PDO;

/**
 * PDO repository for synchronized KSeF FA(3) invoice references, customer portal invoice listings,
 * and order KSeF backfill on the CMS tier.
 */
final readonly class SqlTierOrderKsefInvoiceRepository implements CmsOrderKsefInvoiceRepositoryInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
    }

    /**
     * Counts BOLA- and lease-isolated customer invoices scoped to the customer's orders or verified B2B companies.
     *
     * @param int|list<int>|null $companyId
     * @param list<int>          $orderIds
     */
    public function countCustomerInvoices(int $customerId, int|array|null $companyId, array $orderIds): int
    {
        $tier = ActiveTierContext::tier($this->tablePrefix);
        $invTable = $tier->moduleTable('invoices');
        $invCols = ($this->pdo !== null && $customerId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $invTable)
            : [];
        if ($this->pdo === null || $invCols === []) {
            return 0;
        }

        [$clauses, $params] = $this->buildInvoiceScopeClauses($invCols, $companyId, $orderIds);
        if ($clauses === []) {
            return 0;
        }

        $quotedInv = SqlIdentifierValidator::quote($invTable);
        $filterSql = $this->buildInvoiceVisibilityAndLeaseSql($tier, $invCols, $customerId, $companyId);
        $whereScope = implode(' OR ', $clauses);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quotedInv} i WHERE ({$whereScope}){$filterSql}");
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Fetches BOLA- and lease-isolated customer invoices scoped to the customer's orders or verified B2B companies.
     *
     * @param int|list<int>|null $companyId
     * @param list<int>          $orderIds
     * @return list<array<string, mixed>>
     */
    public function fetchCustomerInvoices(
        int $customerId,
        int|array|null $companyId,
        array $orderIds,
        int $limit = 60,
        int $offset = 0,
    ): array {
        $tier = ActiveTierContext::tier($this->tablePrefix);
        $invTable = $tier->moduleTable('invoices');
        $invCols = ($this->pdo !== null && $customerId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $invTable)
            : [];
        if ($this->pdo === null || $invCols === []) {
            return [];
        }

        [$clauses, $params] = $this->buildInvoiceScopeClauses($invCols, $companyId, $orderIds);
        if ($clauses === []) {
            return [];
        }

        $ordersTable = $tier->moduleTable('orders');
        $hasOrders = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable) !== [];
        $quotedInv = SqlIdentifierValidator::quote($invTable);
        $joinSql = $hasOrders
            ? ('LEFT JOIN ' . SqlIdentifierValidator::quote($ordersTable) . ' o ON o.`id` = i.`order_id` ')
            : '';
        $orderNoExpr = $hasOrders ? 'COALESCE(o.`order_number`, \'\') AS `order_number`' : '\'\' AS `order_number`';
        $filterSql = $this->buildInvoiceVisibilityAndLeaseSql($tier, $invCols, $customerId, $companyId);
        $whereScope = implode(' OR ', $clauses);
        $orderBy = isset($invCols['issue_date']) ? 'i.`issue_date` DESC, i.`id` DESC' : 'i.`id` DESC';
        $safeLimit = max(1, min(200, $limit));
        $safeOffset = max(0, $offset);
        $stmt = $this->pdo->prepare(
            'SELECT i.`id`, i.`order_id`, i.`invoice_number`, i.`invoice_kind`, i.`invoice_status`, '
            . 'i.`issue_date`, i.`payment_due_date`, i.`payment_status`, i.`currency`, '
            . 'i.`subtotal`, i.`tax_total`, i.`grand_total`, i.`ksef_number`, '
            . "{$orderNoExpr} "
            . "FROM {$quotedInv} i {$joinSql}"
            . "WHERE ({$whereScope}){$filterSql} "
            . "ORDER BY {$orderBy} LIMIT :inv_lim OFFSET :inv_off"
        );
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, PDO::PARAM_INT);
        }
        $stmt->bindValue(':inv_lim', $safeLimit, PDO::PARAM_INT);
        $stmt->bindValue(':inv_off', $safeOffset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $invCols
     * @param int|list<int>|null   $companyId
     * @param list<int>            $orderIds
     * @return array{0: list<string>, 1: array<string, int>}
     */
    private function buildInvoiceScopeClauses(array $invCols, int|array|null $companyId, array $orderIds): array
    {
        $clauses = [];
        $params = [];
        $cleanCompanyIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($companyId ?? [])),
            static fn(int $id): bool => $id > 0
        )));
        if ($cleanCompanyIds !== [] && isset($invCols['company_id'])) {
            $cPhs = [];
            foreach ($cleanCompanyIds as $idx => $cid) {
                $key = ':scid_' . $idx;
                $params[$key] = $cid;
                $cPhs[] = $key;
            }
            $clauses[] = 'i.`company_id` IN (' . implode(', ', $cPhs) . ')';
        }
        $cleanOrderIds = array_values(array_filter(
            array_map('intval', $orderIds),
            static fn(int $id): bool => $id > 0
        ));
        if ($cleanOrderIds !== [] && isset($invCols['order_id'])) {
            $phs = [];
            foreach ($cleanOrderIds as $idx => $oid) {
                $key = ':inv_oid_' . $idx;
                $params[$key] = $oid;
                $phs[] = $key;
            }
            $clauses[] = 'i.`order_id` IN (' . implode(', ', $phs) . ')';
        }

        return [$clauses, $params];
    }

    /**
     * @param array<string, mixed> $invCols
     * @param int|list<int>|null   $companyId
     */
    private function buildInvoiceVisibilityAndLeaseSql(
        \App\Core\Tier\Domain\Model\AppTier $tier,
        array $invCols,
        int $customerId,
        int|array|null $companyId
    ): string {
        $sharedSql = isset($invCols['is_shared']) ? ' AND COALESCE(i.`is_shared`, 1) = 1' : '';
        $accessSql = isset($invCols['special_access']) ? ' AND COALESCE(i.`special_access`, 1) = 1' : '';
        $leaseSql = ($this->pdo !== null && $this->tablePrefix === ActiveTierContext::prefix())
            ? OnDemandLeaseSqlClauseBuilder::buildClause(
                $this->pdo,
                $tier,
                'invoices',
                'i.`id`',
                'i.`is_ephemeral`',
                $customerId,
                $companyId
            )
            : '';

        return $sharedSql . $accessSql . $leaseSql;
    }

    /**
     * @return array{ksef_number: string, invoice_number: string}
     */
    public function findSyncedInvoiceMetadata(int $orderId): array
    {
        $invTable = ActiveTierContext::tier($this->tablePrefix)->moduleTable('invoices');
        $columns = ($this->pdo !== null && $orderId > 0)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $invTable)
            : [];
        if ($this->pdo === null || $columns === []) {
            return ['ksef_number' => '', 'invoice_number' => ''];
        }

        $hasInvNo = isset($columns['invoice_number']);
        $selectCols = $hasInvNo ? '`ksef_number`, `invoice_number`' : '`ksef_number`';
        $quotedInvoices = SqlIdentifierValidator::quote($invTable);
        $stmt = $this->pdo->prepare(
            "SELECT {$selectCols} FROM {$quotedInvoices} "
            . 'WHERE `order_id` = :oid AND COALESCE(`special_access`, 1) = 1 ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([':oid' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['ksef_number' => '', 'invoice_number' => ''];
        }

        return [
            'ksef_number'    => trim((string) ($row['ksef_number'] ?? '')),
            'invoice_number' => trim((string) ($row['invoice_number'] ?? '')),
        ];
    }

    public function syncIssuedOrderKsefReference(int $orderId): string
    {
        $syncedKsef = $this->findSyncedInvoiceMetadata($orderId)['ksef_number'];
        if ($syncedKsef !== '' && $this->pdo !== null) {
            (new SqlTierCheckoutLogisticsRepository($this->pdo, $this->tablePrefix))
                ->assignKsefReferenceNumberIfEmpty($orderId, $syncedKsef);
        }

        return $syncedKsef;
    }

    public function hasStorefrontSettingsTable(): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        $settingsTable = ActiveTierContext::tier($this->tablePrefix)->coreTable('settings_records');

        return SqlTableSchemaHelper::tableExists($this->pdo, $settingsTable);
    }
}
