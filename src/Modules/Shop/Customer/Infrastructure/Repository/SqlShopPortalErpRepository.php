<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bMembershipRepository;
use PDO;

/**
 * PDO repository for Customer Portal 2.0 ERP bridge (`#99 Digitals`, `#92 SoldItems`, `#51 Contracts`,
 * `#75 Projects`, `#84 Calendar`, Smart Reorder) and Customer Address Book.
 */
final readonly class SqlShopPortalErpRepository
{
    private const string SQL_FROM_OPEN = 'FROM `';
    private const string SQL_AND_SPECIAL_ACCESS = ' AND `special_access` = 1';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    public function countCustomerOrders(int $customerId): int
    {
        $ordersTable = $this->ordersTable();
        if (
            !$this->isEmailVerified($customerId)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable) === []
        ) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$ordersTable}` WHERE `user_id` = :uid AND `special_access` = 1"
        );
        $stmt->execute([':uid' => $customerId]);

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    public function hasCustomerOrder(int $orderId, int $customerId): bool
    {
        if (!$this->isEmailVerified($customerId)) {
            return false;
        }
        $ordersTable = $this->ordersTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $access = isset($cols['special_access']) ? self::SQL_AND_SPECIAL_ACCESS : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$ordersTable}` WHERE `id` = :oid AND `user_id` = :uid{$access} LIMIT 1"
        );
        $stmt->execute([':oid' => $orderId, ':uid' => $customerId]);

        return (bool) $stmt->fetchColumn();
    }

    public function cancelUnpaidCustomerOrder(int $orderId, int $customerId): bool
    {
        if (!$this->isEmailVerified($customerId)) {
            return false;
        }

        return (new SqlShopOrderCancellationRepository($this->pdo, $this->tablePrefix))
            ->cancelUnpaidCustomerOrder($orderId, $customerId);
    }

    /** @return list<array<string, mixed>> */
    public function fetchReorderItems(int $orderId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `item_type`, `product_id`, `variant_id`, `service_id`, `quantity` '
            . "FROM `{$this->tablePrefix}mod_order_items_records` WHERE `order_id` = :oid"
        );
        $stmt->execute([':oid' => $orderId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function fetchPaidDigitalDeliveries(int $customerId): array
    {
        $deliveriesTable = $this->tablePrefix . 'mod_digital_deliveries_records';
        if (
            !$this->isEmailVerified($customerId)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $deliveriesTable) === []
        ) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT d.`id`, d.`order_id`, o.`order_number`, d.`digital_name`, d.`license_key`, '
            . 'd.`download_url`, d.`download_count`, d.`expires_at`, d.`created_at` '
            . "FROM `{$deliveriesTable}` d "
            . 'INNER JOIN `' . $this->ordersTable() . '` o ON o.`id` = d.`order_id` '
            . "WHERE d.`customer_id` = :cid AND o.`payment_status` = 'paid' AND d.`special_access` = 1 "
            . 'ORDER BY d.`id` DESC LIMIT 50'
        );
        $stmt->execute([':cid' => $customerId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<int> $crmOrderIds
     * @param list<int> $shopOrderIds
     * @return list<array<string, mixed>>
     */
    public function fetchSoldItemsByScope(
        ?int $crmCompanyId,
        array $crmOrderIds,
        ?int $shopCompanyId = null,
        array $shopOrderIds = []
    ): array {
        $soldItemsTable = $this->tablePrefix . 'mod_sold_items_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $soldItemsTable) === []) {
            return [];
        }
        [$clauses, $params] = $this->buildCompanyClauses($shopCompanyId, $crmCompanyId);
        if ($shopOrderIds !== []) {
            $clauses[] = $this->appendInClause('order_id', $shopOrderIds, 'shoid', $params);
        }
        if ($crmOrderIds !== []) {
            $clauses[] = $this->appendInClause('crm_order_id', $crmOrderIds, 'soid', $params);
        }
        return $clauses === [] ? [] : $this->queryScopedRows(
            $soldItemsTable,
            '`id`, `crm_sold_item_id`, `sold_item_no`, `sold_item_name`, `item_type`, `status`, '
            . '`identifier`, `quantity`, `sold_date`, `expiry_date`, `order_id`, `crm_order_id`',
            $clauses, $params, 60
        );
    }

    /** @return list<array<string, mixed>> */
    public function fetchCompanyContracts(?int $crmCompanyId, ?int $shopCompanyId = null): array
    {
        $contractsTable = $this->tablePrefix . 'mod_contracts_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $contractsTable) === []) {
            return [];
        }
        [$clauses, $params] = $this->buildCompanyClauses($shopCompanyId, $crmCompanyId);
        return $clauses === [] ? [] : $this->queryScopedRows(
            $contractsTable,
            '`id`, `crm_contract_id`, `contract_no`, `contract_name`, `sla_level`, `contract_status`, '
            . '`included_hours`, `used_hours_current_cycle`, `remaining_hours_current_cycle`, `start_date`, `end_date`',
            $clauses, $params, 20
        );
    }

    /**
     * @param list<int> $shopContractIds
     * @param list<int> $crmContractIds
     * @return list<array<string, mixed>>
     */
    public function fetchProjectsByContractIds(array $shopContractIds, array $crmContractIds = []): array
    {
        $projectsTable = $this->tablePrefix . 'mod_projects_records';
        if (
            ($shopContractIds === [] && $crmContractIds === [])
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $projectsTable) === []
        ) {
            return [];
        }
        $clauses = [];
        $params = [];
        if ($shopContractIds !== []) {
            $clauses[] = $this->appendInClause('contract_id', $shopContractIds, 'p_scid', $params);
        }
        if ($crmContractIds !== []) {
            $clauses[] = $this->appendInClause('crm_contract_id', $crmContractIds, 'p_ccid', $params);
        }
        return $this->queryScopedRows(
            $projectsTable,
            '`id`, `crm_project_id`, `project_name`, `project_status`, `progress`, `start_date`, `target_end_date`',
            $clauses, $params, 20
        );
    }

    /** @return array{0: list<string>, 1: array<string, mixed>} */
    private function buildCompanyClauses(?int $shopCompanyId, ?int $crmCompanyId): array
    {
        $clauses = [];
        $params = [];
        if ($shopCompanyId !== null && $shopCompanyId > 0) {
            $clauses[] = '`company_id` = :scid';
            $params[':scid'] = $shopCompanyId;
        }
        if ($crmCompanyId !== null && $crmCompanyId > 0) {
            $clauses[] = '`crm_company_id` = :ccid';
            $params[':ccid'] = $crmCompanyId;
        }
        return [$clauses, $params];
    }

    /**
     * @param list<string>         $clauses
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function queryScopedRows(string $table, string $cols, array $clauses, array $params, int $limit): array
    {
        $whereSql = implode(' OR ', $clauses);
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} " . self::SQL_FROM_OPEN . "{$table}` WHERE ({$whereSql}) AND `special_access` = 1 "
            . "ORDER BY `id` DESC LIMIT {$limit}"
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function isCalendarTableAvailable(): bool
    {
        return $this->appointmentsRepo()->isCalendarTableAvailable();
    }

    public function hasAppointmentConflict(string $startStr, string $endStr): bool
    {
        return $this->appointmentsRepo()->hasAppointmentConflict($startStr, $endStr);
    }

    /** @param array<string, mixed> $params */
    public function insertServiceAppointment(array $params): int
    {
        return $this->appointmentsRepo()->insertServiceAppointment($params);
    }

    /** @param array<string, mixed> $params */
    public function bookServiceAppointmentAtomic(string $startStr, string $endStr, array $params): ?int
    {
        return $this->appointmentsRepo()->bookServiceAppointmentAtomic($startStr, $endStr, $params);
    }

    public function cancelServiceAppointment(int $appointmentId): void
    {
        $this->appointmentsRepo()->cancelServiceAppointment($appointmentId);
    }

    /** @return list<array<string, mixed>> */
    public function fetchUpcomingAppointments(int $customerId): array
    {
        return $this->appointmentsRepo()->fetchUpcomingAppointments($customerId);
    }

    public function countActiveFutureAppointments(int $customerId, string $nowStr): int
    {
        return $this->appointmentsRepo()->countActiveFutureAppointments($customerId, $nowStr);
    }

    public function isCustomerEmailVerified(int $customerId): bool
    {
        return $this->isEmailVerified($customerId);
    }

    public function hasPaidCustomerOrder(int $customerId): bool
    {
        $ordersTable = $this->tablePrefix . 'mod_orders_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        if ($customerId <= 0 || $cols === []) {
            return false;
        }
        $payClause = isset($cols['payment_status']) ? " AND `payment_status` = 'paid'" : '';
        $accClause = isset($cols['special_access']) ? self::SQL_AND_SPECIAL_ACCESS : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$ordersTable}` WHERE `user_id` = :uid{$payClause}{$accClause} LIMIT 1"
        );
        $stmt->execute([':uid' => $customerId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return array{0: list<int>, 1: list<int>} */
    public function fetchCustomerOrderIdPairs(int $customerId): array
    {
        $ordersTable = $this->ordersTable();
        if (
            !$this->isEmailVerified($customerId)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable) === []
        ) {
            return [[], []];
        }
        $stmt = $this->pdo->prepare("SELECT `id`, `crm_order_id` FROM `{$ordersTable}` WHERE `user_id` = :uid");
        $stmt->execute([':uid' => $customerId]);
        $shopIds = [];
        $crmIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $shopIds[] = (int) $r['id'];
            if (!empty($r['crm_order_id'])) {
                $crmIds[] = (int) $r['crm_order_id'];
            }
        }

        return [$shopIds, $crmIds];
    }

    /** @return array{0: ?int, 1: ?int} */
    public function fetchCustomerCompanyPair(int $customerId): array
    {
        return (new SqlShopB2bMembershipRepository($this->pdo, $this->tablePrefix))
            ->fetchVerifiedCustomerCompanyPair($customerId);
    }

    /** @return list<array<string, mixed>> */
    public function fetchCustomerAddresses(int $userId): array
    {
        return $this->addressesRepo()->fetchCustomerAddresses($userId);
    }

    /** @param array<string, mixed> $params */
    public function insertCustomerAddress(int $userId, int $isDefault, array $params): int
    {
        return $this->addressesRepo()->insertCustomerAddress($userId, $isDefault, $params);
    }

    /** @return ?array<string, mixed> */
    public function findShopCompanyByVatIds(string $cleanNip, string $digitsOnly): ?array
    {
        return $this->addressesRepo()->findShopCompanyByVatIds($cleanNip, $digitsOnly);
    }

    private function isEmailVerified(int $customerId): bool
    {
        return SqlShopCustomerEmailVerificationRepository::isCustomerEmailVerified(
            $this->pdo,
            $customerId,
            $this->tablePrefix
        );
    }

    private function appointmentsRepo(): SqlShopServiceAppointmentRepository
    {
        return new SqlShopServiceAppointmentRepository($this->pdo, $this->tablePrefix);
    }

    private function addressesRepo(): SqlShopCustomerAddressRepository
    {
        return new SqlShopCustomerAddressRepository($this->pdo, $this->tablePrefix);
    }

    private function ordersTable(): string
    {
        return $this->tablePrefix . 'mod_orders_records';
    }

    /** @param list<int> $ids @param array<string, mixed> $params */
    private function appendInClause(string $column, array $ids, string $prefix, array &$params): string
    {
        $phs = [];
        foreach ($ids as $idx => $id) {
            $params[':' . $prefix . $idx] = $id;
            $phs[] = ':' . $prefix . $idx;
        }
        return '`' . $column . '` IN (' . implode(', ', $phs) . ')';
    }
}
