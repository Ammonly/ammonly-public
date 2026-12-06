<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * BOLA-scoped lookup repository resolving owned orders, contracts, and sold items
 * for storefront customer ticket creation and form relation dropdowns.
 */
final readonly class SqlShopTicketOwnedRelationRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    /**
     * @return array{id: int, crm_order_id: ?int, order_number: string}|null
     */
    public function findOwnedOrderSummary(int $customerId, ?int $shopCompanyId, int $orderId): ?array
    {
        $ordersTable = $this->ordersTable();
        if ($orderId <= 0 || !$this->hasTable($ordersTable)) {
            return null;
        }
        $where = $shopCompanyId !== null ? '(`user_id` = :uid OR `company_id` = :scid)' : '`user_id` = :uid';
        $params = [':oid' => $orderId, ':uid' => $customerId]
            + ($shopCompanyId !== null ? [':scid' => $shopCompanyId] : []);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `crm_order_id`, `order_number` FROM `{$ordersTable}` "
            . "WHERE `id` = :oid AND {$where} AND COALESCE(`special_access`, 1) = 1 LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'           => (int) $row['id'],
            'crm_order_id' => !empty($row['crm_order_id']) ? (int) $row['crm_order_id'] : null,
            'order_number' => (string) $row['order_number'],
        ];
    }

    /**
     * @return array{id: int, crm_contract_id: ?int, contract_no: string}|null
     */
    public function findOwnedContractSummary(?int $shopCompanyId, ?int $crmCompanyId, int $contractId): ?array
    {
        $contractsTable = $this->contractsTable();
        if (
            $contractId <= 0
            || ($shopCompanyId === null && $crmCompanyId === null)
            || !$this->hasTable($contractsTable)
        ) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `crm_contract_id`, `contract_no` FROM `{$contractsTable}` "
            . 'WHERE `id` = :id AND COALESCE(`special_access`, 1) = 1 '
            . 'AND (`company_id` = :scid OR `crm_company_id` = :ccid) LIMIT 1'
        );
        $stmt->execute([':id' => $contractId, ':scid' => $shopCompanyId ?? -1, ':ccid' => $crmCompanyId ?? -1]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'              => (int) $row['id'],
            'crm_contract_id' => !empty($row['crm_contract_id']) ? (int) $row['crm_contract_id'] : null,
            'contract_no'     => (string) ($row['contract_no'] ?? ('#' . $contractId)),
        ];
    }

    /**
     * @return array{id: int, crm_sold_item_id: ?int, sold_item_name: string}|null
     */
    public function findOwnedSoldItemSummary(
        int $customerId,
        ?int $shopCompanyId,
        ?int $crmCompanyId,
        int $soldItemId
    ): ?array {
        $soldItemsTable = $this->soldItemsTable();
        if ($soldItemId <= 0 || !$this->hasTable($soldItemsTable)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT s.`id`, s.`crm_sold_item_id`, s.`sold_item_name` FROM `{$soldItemsTable}` s "
            . 'LEFT JOIN `' . $this->ordersTable() . '` o ON o.`id` = s.`order_id` '
            . 'WHERE s.`id` = :id AND COALESCE(s.`special_access`, 1) = 1 '
            . 'AND (o.`user_id` = :uid OR s.`company_id` = :scid OR s.`crm_company_id` = :ccid) LIMIT 1'
        );
        $stmt->execute([
            ':id'   => $soldItemId,
            ':uid'  => $customerId,
            ':scid' => $shopCompanyId ?? -1,
            ':ccid' => $crmCompanyId ?? -1,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'               => (int) $row['id'],
            'crm_sold_item_id' => !empty($row['crm_sold_item_id']) ? (int) $row['crm_sold_item_id'] : null,
            'sold_item_name'   => (string) $row['sold_item_name'],
        ];
    }

    /**
     * @return array{
     *     orders: list<array<string, mixed>>,
     *     contracts: list<array<string, mixed>>,
     *     sold_items: list<array<string, mixed>>
     * }
     */
    public function loadCreationFormRelationOptions(
        int $customerId,
        ?int $shopCompanyId,
        ?int $crmCompanyId
    ): array {
        return [
            'orders'     => $this->fetchOwnedOrdersList($customerId, $shopCompanyId),
            'contracts'  => $this->fetchOwnedContractsList($shopCompanyId, $crmCompanyId),
            'sold_items' => $this->fetchOwnedSoldItemsList($customerId, $shopCompanyId, $crmCompanyId),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function fetchOwnedOrdersList(int $customerId, ?int $shopCompanyId): array
    {
        $ordersTable = $this->ordersTable();
        if (!$this->hasTable($ordersTable)) {
            return [];
        }
        $where = $shopCompanyId !== null ? '(`user_id` = :uid OR `company_id` = :scid)' : '`user_id` = :uid';
        $params = [':uid' => $customerId];
        if ($shopCompanyId !== null) {
            $params[':scid'] = $shopCompanyId;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `order_number`, `status`, `total_gross`, `currency`, `created_at` '
            . "FROM `{$ordersTable}` WHERE {$where} AND COALESCE(`special_access`, 1) = 1 "
            . 'ORDER BY `id` DESC LIMIT 40'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function fetchOwnedContractsList(?int $shopCompanyId, ?int $crmCompanyId): array
    {
        $contractsTable = $this->contractsTable();
        if (($shopCompanyId === null && $crmCompanyId === null) || !$this->hasTable($contractsTable)) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `contract_no`, `contract_name`, `sla_level` FROM `{$contractsTable}` "
            . 'WHERE COALESCE(`special_access`, 1) = 1 AND (`company_id` = :scid OR `crm_company_id` = :ccid) '
            . 'ORDER BY `id` DESC LIMIT 30'
        );
        $stmt->execute([':scid' => $shopCompanyId ?? -1, ':ccid' => $crmCompanyId ?? -1]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function fetchOwnedSoldItemsList(int $customerId, ?int $shopCompanyId, ?int $crmCompanyId): array
    {
        $soldItemsTable = $this->soldItemsTable();
        if (!$this->hasTable($soldItemsTable)) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT s.`id`, s.`sold_item_no`, s.`sold_item_name`, s.`identifier` '
            . "FROM `{$soldItemsTable}` s "
            . 'LEFT JOIN `' . $this->ordersTable() . '` o ON o.`id` = s.`order_id` '
            . 'WHERE COALESCE(s.`special_access`, 1) = 1 '
            . 'AND (o.`user_id` = :uid OR s.`company_id` = :scid OR s.`crm_company_id` = :ccid) '
            . 'ORDER BY s.`id` DESC LIMIT 40'
        );
        $stmt->execute([':uid' => $customerId, ':scid' => $shopCompanyId ?? -1, ':ccid' => $crmCompanyId ?? -1]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function hasTable(string $tableName): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) !== [];
    }

    private function ordersTable(): string
    {
        return $this->tablePrefix . 'mod_orders_records';
    }

    private function contractsTable(): string
    {
        return $this->tablePrefix . 'mod_contracts_records';
    }

    private function soldItemsTable(): string
    {
        return $this->tablePrefix . 'mod_sold_items_records';
    }
}
