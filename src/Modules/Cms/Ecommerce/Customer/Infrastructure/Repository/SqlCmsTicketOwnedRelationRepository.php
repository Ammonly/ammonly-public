<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * BOLA-scoped lookup repository resolving owned orders, contracts, and sold items
 * for CMS customer ticket creation and form relation dropdowns.
 */
final readonly class SqlCmsTicketOwnedRelationRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    /**
     * @return array{id: int, order_number: string}|null
     */
    public function findOwnedOrderSummary(int $customerId, ?int $companyId, int $orderId): ?array
    {
        $ordersTable = $this->ordersTable();
        if ($orderId <= 0 || !$this->hasTable($ordersTable)) {
            return null;
        }
        $where = $companyId !== null ? '(`user_id` = :uid OR `company_id` = :scid)' : '`user_id` = :uid';
        $params = [':oid' => $orderId, ':uid' => $customerId]
            + ($companyId !== null ? [':scid' => $companyId] : []);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `order_number` FROM `{$ordersTable}` "
            . "WHERE `id` = :oid AND {$where} AND COALESCE(`special_access`, 1) = 1 LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'           => (int) $row['id'],
            'order_number' => (string) $row['order_number'],
        ];
    }

    /**
     * @return array{id: int, contract_no: string}|null
     */
    public function findOwnedContractSummary(?int $companyId, int $contractId): ?array
    {
        $contractsTable = $this->contractsTable();
        if ($contractId <= 0 || $companyId === null || !$this->hasTable($contractsTable)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `contract_no` FROM `{$contractsTable}` "
            . 'WHERE `id` = :id AND COALESCE(`special_access`, 1) = 1 AND `company_id` = :scid LIMIT 1'
        );
        $stmt->execute([':id' => $contractId, ':scid' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'          => (int) $row['id'],
            'contract_no' => (string) ($row['contract_no'] ?? ('#' . $contractId)),
        ];
    }

    /**
     * @return array{id: int, sold_item_name: string}|null
     */
    public function findOwnedSoldItemSummary(int $customerId, ?int $companyId, int $soldItemId): ?array
    {
        $soldItemsTable = $this->soldItemsTable();
        if ($soldItemId <= 0 || !$this->hasTable($soldItemsTable)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT s.`id`, s.`sold_item_name` FROM `{$soldItemsTable}` s "
            . 'LEFT JOIN `' . $this->ordersTable() . '` o ON o.`id` = s.`order_id` '
            . 'WHERE s.`id` = :id AND COALESCE(s.`special_access`, 1) = 1 '
            . 'AND (o.`user_id` = :uid OR s.`company_id` = :scid) LIMIT 1'
        );
        $stmt->execute([':id' => $soldItemId, ':uid' => $customerId, ':scid' => $companyId ?? -1]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        return [
            'id'             => (int) $row['id'],
            'sold_item_name' => (string) $row['sold_item_name'],
        ];
    }

    /**
     * @return array{
     *     orders: list<array<string, mixed>>,
     *     contracts: list<array<string, mixed>>,
     *     sold_items: list<array<string, mixed>>
     * }
     */
    public function loadCreationFormRelationOptions(int $customerId, ?int $companyId): array
    {
        return [
            'orders'     => $this->fetchOwnedOrdersList($customerId, $companyId),
            'contracts'  => $this->fetchOwnedContractsList($companyId),
            'sold_items' => $this->fetchOwnedSoldItemsList($customerId, $companyId),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function fetchOwnedOrdersList(int $customerId, ?int $companyId): array
    {
        $ordersTable = $this->ordersTable();
        if (!$this->hasTable($ordersTable)) {
            return [];
        }
        $where = $companyId !== null ? '(`user_id` = :uid OR `company_id` = :scid)' : '`user_id` = :uid';
        $params = [':uid' => $customerId];
        if ($companyId !== null) {
            $params[':scid'] = $companyId;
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
    private function fetchOwnedContractsList(?int $companyId): array
    {
        $contractsTable = $this->contractsTable();
        if ($companyId === null || !$this->hasTable($contractsTable)) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `contract_no`, `contract_name`, `sla_level` FROM `{$contractsTable}` "
            . 'WHERE COALESCE(`special_access`, 1) = 1 AND `company_id` = :scid '
            . 'ORDER BY `id` DESC LIMIT 30'
        );
        $stmt->execute([':scid' => $companyId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function fetchOwnedSoldItemsList(int $customerId, ?int $companyId): array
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
            . 'AND (o.`user_id` = :uid OR s.`company_id` = :scid) '
            . 'ORDER BY s.`id` DESC LIMIT 40'
        );
        $stmt->execute([':uid' => $customerId, ':scid' => $companyId ?? -1]);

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
