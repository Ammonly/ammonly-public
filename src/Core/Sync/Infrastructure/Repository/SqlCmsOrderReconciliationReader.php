<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Read-side SQL query helper resolving unsynced active CMS orders and linked CMS <-> Workspace order pairs
 * for batch order reconciliation via `core_sync_identity_map` and `order_number`.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsOrderReconciliationReader
{
    public function __construct(
        private SqlCmsCustomerSyncHelper $helper
    ) {
    }

    /** @return list<int> */
    public function findUnsyncedShopOrderIds(int $limit = 100): array
    {
        if (!$this->hasOrderTables()) {
            return [];
        }
        $ordersTable = AppTier::cms()->moduleTable('orders');
        $cols = $this->helper->getColumns($ordersTable);
        $conds = [];
        if (in_array('is_shared', $cols, true)) {
            $conds[] = '`is_shared` = 1';
        }
        if (in_array('special_access', $cols, true)) {
            $conds[] = 'COALESCE(`special_access`, 1) = 1';
        }
        $map = (new SqlSyncIdentityMapRepository($this->helper->getPdo()))
            ->buildUnmappedSourceClause("`{$ordersTable}`.`id`", 'cms', 'cms_orders', 'workspace', 'orders');
        if ($map !== null) {
            $conds[] = $map['sql'];
        }
        $whereSql = $conds !== [] ? ('WHERE ' . implode(' AND ', $conds)) : '';
        $safeLimit = max(1, min(500, $limit));
        $stmt = $this->helper->getPdo()->prepare(
            "SELECT `id` FROM `{$ordersTable}` {$whereSql} ORDER BY `id` ASC LIMIT {$safeLimit}"
        );
        $stmt->execute($map['params'] ?? []);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<array<string, mixed>> */
    public function findLinkedOrderPairsForReconciliation(int $limit = 200): array
    {
        if (!$this->hasOrderTables()) {
            return [];
        }
        $ordersTable = AppTier::cms()->moduleTable('orders');
        $shopStmt = $this->helper->getPdo()->prepare(
            "SELECT `id`, `order_number`, `status` FROM `{$ordersTable}` ORDER BY `id` DESC LIMIT :lim"
        );
        $shopStmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $shopStmt->execute();
        $shopRows = $shopStmt->fetchAll(PDO::FETCH_ASSOC);
        $this->hydrateMappedWorkspaceOrderIds($shopRows);

        [$crmById, $crmByNo] = $this->fetchMatchingCrmOrders($shopRows);
        if ($crmById === [] && $crmByNo === []) {
            return [];
        }

        return $this->correlatePairs($shopRows, $crmById, $crmByNo);
    }

    /** @param list<array<string, mixed>> $shopRows */
    private function hydrateMappedWorkspaceOrderIds(array &$shopRows): void
    {
        $idMap = new SqlSyncIdentityMapRepository($this->helper->getPdo());
        foreach ($shopRows as &$row) {
            $sid = (int) ($row['id'] ?? 0);
            $mapped = $sid > 0
                ? ($idMap->resolveTargetId('cms', 'cms_orders', $sid, 'workspace', 'orders')
                    ?? $idMap->resolveTargetId('cms', 'orders', $sid, 'workspace', 'orders'))
                : null;
            $row['mapped_workspace_id'] = ($mapped !== null && $mapped > 0) ? $mapped : null;
        }
        unset($row);
    }

    private function hasOrderTables(): bool
    {
        return $this->helper->tableExists(AppTier::workspace()->moduleTable('orders'))
            && $this->helper->tableExists(AppTier::cms()->moduleTable('orders'));
    }

    /**
     * @param list<array<string, mixed>> $shopRows
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private function fetchMatchingCrmOrders(array $shopRows): array
    {
        $wsTable = AppTier::workspace()->moduleTable('orders');
        $crmIds = array_values(array_filter(array_map(
            static fn(array $s): int => (int) ($s['mapped_workspace_id'] ?? 0),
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

        $crmCols = $this->helper->getColumns($wsTable);
        $saCol = in_array('special_access', $crmCols, true) ? '`special_access`' : '1 AS `special_access`';
        $crmStmt = $this->helper->getPdo()->prepare(
            "SELECT `id`, `order_number`, `order_status`, {$saCol} FROM `{$wsTable}` WHERE "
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
     * @param list<array<string, mixed>>          $shopRows
     * @param array<int, array<string, mixed>>    $crmById
     * @param array<string, array<string, mixed>> $crmByNo
     * @return list<array<string, mixed>>
     */
    private function correlatePairs(array $shopRows, array $crmById, array $crmByNo): array
    {
        $pairs = [];
        foreach ($shopRows as $s) {
            $mappedId = isset($s['mapped_workspace_id']) && (int) $s['mapped_workspace_id'] > 0
                ? (int) $s['mapped_workspace_id']
                : null;
            $c = ($mappedId !== null ? ($crmById[$mappedId] ?? null) : null)
                ?? ($crmByNo[(string) $s['order_number']] ?? null);
            if ($c !== null) {
                $pairs[] = [
                    'crm_id'         => (int) $c['id'],
                    'order_number'   => (string) $c['order_number'],
                    'order_status'   => (string) $c['order_status'],
                    'special_access' => (int) ($c['special_access'] ?? 1),
                    'shop_id'        => (int) $s['id'],
                    'shop_status'    => (string) $s['status'],
                    'is_mapped'      => $mappedId === (int) $c['id'],
                ];
            }
        }

        return $pairs;
    }
}
