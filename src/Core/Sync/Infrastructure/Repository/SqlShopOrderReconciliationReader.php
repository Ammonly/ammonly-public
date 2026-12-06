<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Read-side SQL query helper resolving unsynced active Shop orders and linked Shop <-> CRM order pairs
 * for batch order reconciliation.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopOrderReconciliationReader
{
    public function __construct(
        private SqlShopCustomerSyncHelper $helper
    ) {
    }

    /** @return list<int> */
    public function findUnsyncedShopOrderIds(int $limit = 100): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->hasOrderTables()) {
            return [];
        }
        $cols = $this->helper->getColumns(AppTier::shop()->moduleTable('orders'));
        $conds = ['`crm_order_id` IS NULL'];
        if (in_array('is_shared', $cols, true)) {
            $conds[] = '`is_shared` = 1';
        }
        if (in_array('special_access', $cols, true)) {
            $conds[] = 'COALESCE(`special_access`, 1) = 1';
        }
        $whereSql = implode(' AND ', $conds);
        $stmt = $this->helper->pdoForTable(AppTier::shop()->moduleTable('orders'))->prepare(
            "SELECT `id` FROM `{$shopPrefix}mod_orders_records` WHERE {$whereSql} ORDER BY `id` ASC LIMIT :lim"
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string, mixed>> */
    public function findLinkedOrderPairsForReconciliation(int $limit = 200): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->hasOrderTables()) {
            return [];
        }
        $shopStmt = $this->helper->pdoForTable(AppTier::shop()->moduleTable('orders'))->prepare(
            'SELECT `id`, `order_number`, `status`, `crm_order_id` '
            . "FROM `{$shopPrefix}mod_orders_records` ORDER BY `id` DESC LIMIT :lim"
        );
        $shopStmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $shopStmt->execute();
        $shopRows = $shopStmt->fetchAll(PDO::FETCH_ASSOC);

        [$crmById, $crmByNo] = $this->fetchMatchingCrmOrders($shopRows);
        if ($crmById === [] && $crmByNo === []) {
            return [];
        }

        return $this->correlatePairs($shopRows, $crmById, $crmByNo);
    }

    private function hasOrderTables(): bool
    {
        return $this->helper->tableExists(AppTier::crm()->moduleTable('orders'))
            && $this->helper->tableExists(AppTier::shop()->moduleTable('orders'));
    }

    /**
     * @param list<array<string, mixed>> $shopRows
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function fetchMatchingCrmOrders(array $shopRows): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmIds = array_values(array_filter(array_map(
            static fn(array $s): int => (int) ($s['crm_order_id'] ?? 0),
            $shopRows
        )));
        $nos = array_values(array_filter(array_map(
            static fn(array $s): string => trim((string) ($s['order_number'] ?? '')),
            $shopRows
        )));
        $conds = [];
        $bind = [];
        if ($crmIds !== []) {
            $conds[] = '`id` IN (' . implode(',', $crmIds) . ')';
        }
        if ($nos !== []) {
            $conds[] = '`order_number` IN (' . implode(',', array_fill(0, count($nos), '?')) . ')';
            $bind = $nos;
        }
        if ($conds === []) {
            return [[], []];
        }

        $crmCols = $this->helper->getColumns(AppTier::crm()->moduleTable('orders'));
        $saCol = in_array('special_access', $crmCols, true) ? '`special_access`' : '1 AS `special_access`';
        $crmStmt = $this->helper->pdoForTable(AppTier::crm()->moduleTable('orders'))->prepare(
            "SELECT `id`, `order_number`, `order_status`, {$saCol} FROM `{$crmPrefix}mod_orders_records` WHERE "
            . implode(' OR ', $conds)
        );
        $crmStmt->execute($bind);

        $crmById = [];
        $crmByNo = [];
        foreach ($crmStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $crmById[(int) $c['id']] = $c;
            $crmByNo[(string) $c['order_number']] = $c;
        }

        return [$crmById, $crmByNo];
    }

    /**
     * @param list<array<string, mixed>>        $shopRows
     * @param array<int, array<string, mixed>>  $crmById
     * @param array<string, array<string, mixed>> $crmByNo
     * @return list<array<string, mixed>>
     */
    private function correlatePairs(array $shopRows, array $crmById, array $crmByNo): array
    {
        $pairs = [];
        foreach ($shopRows as $s) {
            $cid = isset($s['crm_order_id']) && (int) $s['crm_order_id'] > 0 ? (int) $s['crm_order_id'] : null;
            $c = ($cid !== null ? ($crmById[$cid] ?? null) : null)
                ?? ($crmByNo[(string) $s['order_number']] ?? null);
            if ($c !== null) {
                $pairs[] = [
                    'crm_id'         => (int) $c['id'],
                    'order_number'   => (string) $c['order_number'],
                    'order_status'   => (string) $c['order_status'],
                    'special_access' => (int) ($c['special_access'] ?? 1),
                    'shop_id'        => (int) $s['id'],
                    'shop_status'    => (string) $s['status'],
                    'crm_order_id'   => $s['crm_order_id'],
                ];
            }
        }

        return $pairs;
    }
}
