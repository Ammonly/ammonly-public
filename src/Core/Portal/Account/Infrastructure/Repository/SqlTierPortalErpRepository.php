<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use PDO;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Identity\{ActorEmailVerificationInspector, ActorExternalScopeResolver};
use App\Core\Sync\Vault\Infrastructure\Repository\OnDemandLeaseSqlClauseBuilder;
use App\Core\Tier\Application\Service\ActiveTierContext;

/**
 * PDO repository for Customer Portal 2.0 ERP bridge (`#99 Digitals`, `#92 SoldItems`, `#51 Contracts`,
 * `#75 Projects`, `#84 Calendar`, Smart Reorder) and Customer Address Book.
 */
final readonly class SqlTierPortalErpRepository
{
    private const string SQL_FROM_OPEN = 'FROM `';
    private const string SQL_AND_SPECIAL_ACCESS = ' AND `special_access` = 1';
    private const string COL_ID = '`id`';
    private const string COL_IS_EPHEMERAL = '`is_ephemeral`';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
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
        $leaseSql = $this->leaseClause('orders', self::COL_ID, self::COL_IS_EPHEMERAL, $customerId);
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$ordersTable}` WHERE `user_id` = :uid AND `special_access` = 1{$leaseSql}"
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
        $leaseSql = $this->leaseClause('orders', self::COL_ID, self::COL_IS_EPHEMERAL, $customerId);
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$ordersTable}` WHERE `id` = :oid AND `user_id` = :uid{$access}{$leaseSql} LIMIT 1"
        );
        $stmt->execute([':oid' => $orderId, ':uid' => $customerId]);

        return (bool) $stmt->fetchColumn();
    }

    public function cancelUnpaidCustomerOrder(int $orderId, int $customerId): bool
    {
        if (!$this->isEmailVerified($customerId)) {
            return false;
        }

        return (new SqlTierOrderCancellationRepository($this->pdo, $this->tablePrefix))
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
        $leaseSql = $this->leaseClause('digital_deliveries', 'd.`id`', 'd.`is_ephemeral`', $customerId);
        $stmt = $this->pdo->prepare(
            'SELECT d.`id`, d.`order_id`, o.`order_number`, d.`digital_name`, d.`license_key`, '
            . 'd.`download_url`, d.`download_count`, d.`expires_at`, d.`created_at` '
            . "FROM `{$deliveriesTable}` d "
            . 'INNER JOIN `' . $this->ordersTable() . '` o ON o.`id` = d.`order_id` '
            . "WHERE d.`customer_id` = :cid AND o.`payment_status` = 'paid' "
            . "AND d.`special_access` = 1{$leaseSql} "
            . 'ORDER BY d.`id` DESC LIMIT 50'
        );
        $stmt->execute([':cid' => $customerId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param int|list<int>|null $companyIds
     * @param list<int>          $orderIds
     * @return list<array<string, mixed>>
     */
    public function fetchSoldItemsByScope(
        int|array|null $companyIds,
        array $orderIds = [],
        ?int $customerId = null,
    ): array {
        $soldItemsTable = $this->tablePrefix . 'mod_sold_items_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $soldItemsTable) === []) {
            return [];
        }
        $cleanCompanyIds = $this->normalizePositiveIds($companyIds);
        $clauses = [];
        $params = [];
        if ($cleanCompanyIds !== []) {
            $clauses[] = $this->appendInClause('company_id', $cleanCompanyIds, 'scid', $params);
        }
        if ($orderIds !== []) {
            $clauses[] = $this->appendInClause('order_id', $orderIds, 'shoid', $params);
        }
        return $clauses === [] ? [] : $this->queryScopedRows(
            $soldItemsTable,
            '`id`, `sold_item_no`, `sold_item_name`, `item_type`, `status`, '
            . '`identifier`, `quantity`, `sold_date`, `expiry_date`, `order_id`',
            $clauses,
            $params,
            60,
            $this->leaseClause('sold_items', self::COL_ID, self::COL_IS_EPHEMERAL, $customerId, $cleanCompanyIds)
        );
    }

    /**
     * @param int|list<int>|null $companyIds
     * @return list<array<string, mixed>>
     */
    public function fetchCompanyContracts(int|array|null $companyIds, ?int $customerId = null): array
    {
        $contractsTable = $this->tablePrefix . 'mod_contracts_records';
        $cleanCompanyIds = $this->normalizePositiveIds($companyIds);
        if ($cleanCompanyIds === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $contractsTable) === []) {
            return [];
        }
        $params = [];
        $clauses = [$this->appendInClause('company_id', $cleanCompanyIds, 'scid', $params)];
        return $this->queryScopedRows(
            $contractsTable,
            '`id`, `contract_no`, `contract_name`, `sla_level`, `contract_status`, '
            . '`included_hours`, `used_hours_current_cycle`, `remaining_hours_current_cycle`, `start_date`, `end_date`',
            $clauses,
            $params,
            20,
            $this->leaseClause('contracts', self::COL_ID, self::COL_IS_EPHEMERAL, $customerId, $cleanCompanyIds)
        );
    }

    /**
     * @param list<int>          $contractIds
     * @param int|list<int>|null $companyIds
     * @return list<array<string, mixed>>
     */
    public function fetchProjectsByContractIds(
        array $contractIds,
        ?int $customerId = null,
        int|array|null $companyIds = null,
    ): array {
        $projectsTable = $this->tablePrefix . 'mod_projects_records';
        if ($contractIds === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $projectsTable) === []) {
            return [];
        }
        $params = [];
        $clauses = [$this->appendInClause('contract_id', $contractIds, 'p_scid', $params)];
        return $this->queryScopedRows(
            $projectsTable,
            '`id`, `project_name`, `project_status`, `progress`, `start_date`, `target_end_date`',
            $clauses,
            $params,
            20,
            $this->leaseClause('projects', self::COL_ID, self::COL_IS_EPHEMERAL, $customerId, $companyIds)
        );
    }

    /**
     * @param list<string>         $clauses
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function queryScopedRows(
        string $table,
        string $cols,
        array $clauses,
        array $params,
        int $limit,
        string $extraAndSql = '',
    ): array {
        $whereSql = implode(' OR ', $clauses);
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} " . self::SQL_FROM_OPEN . "{$table}` "
            . "WHERE ({$whereSql}) AND `special_access` = 1{$extraAndSql} "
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
        $leaseSql = $this->leaseClause('orders', self::COL_ID, self::COL_IS_EPHEMERAL, $customerId);
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$ordersTable}` WHERE `user_id` = :uid{$payClause}{$accClause}{$leaseSql} LIMIT 1"
        );
        $stmt->execute([':uid' => $customerId]);

        return $stmt->fetchColumn() !== false;
    }

    /** @return list<int> */
    public function fetchCustomerOrderIds(int $customerId): array
    {
        $ordersTable = $this->ordersTable();
        if (
            !$this->isEmailVerified($customerId)
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable) === []
        ) {
            return [];
        }
        $leaseSql = $this->leaseClause('orders', self::COL_ID, self::COL_IS_EPHEMERAL, $customerId);
        $stmt = $this->pdo->prepare("SELECT `id` FROM `{$ordersTable}` WHERE `user_id` = :uid{$leaseSql}");
        $stmt->execute([':uid' => $customerId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function fetchCustomerCompanyId(int $customerId): ?int
    {
        return (new ActorExternalScopeResolver($this->pdo, $this->tablePrefix))
            ->fetchVerifiedCompanyId($customerId);
    }

    /** @return list<int> */
    public function fetchCustomerCompanyIds(int $customerId): array
    {
        return (new ActorExternalScopeResolver($this->pdo, $this->tablePrefix))
            ->fetchVerifiedCompanyIds($customerId);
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
        return ActorEmailVerificationInspector::isCustomerEmailVerified(
            $this->pdo, $customerId, $this->tablePrefix
        );
    }

    private function appointmentsRepo(): SqlTierServiceAppointmentRepository
    {
        return new SqlTierServiceAppointmentRepository($this->pdo, $this->tablePrefix);
    }

    private function addressesRepo(): SqlTierCustomerAddressRepository
    {
        return new SqlTierCustomerAddressRepository($this->pdo, $this->tablePrefix);
    }

    private function ordersTable(): string { return $this->tablePrefix . 'mod_orders_records'; }

    /** @param int|list<int>|null $companyId */
    private function leaseClause(
        string $module, string $idExpr, string $ephemExpr, ?int $actorId = null, int|array|null $companyId = null,
    ): string {
        return $this->tablePrefix !== ActiveTierContext::prefix()
            ? ''
            : OnDemandLeaseSqlClauseBuilder::buildClause(
                $this->pdo, ActiveTierContext::tier(), $module, $idExpr, $ephemExpr, $actorId, $companyId
            );
    }

    /** @param int|list<int>|null $ids @return list<int> */
    private function normalizePositiveIds(int|array|null $ids): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', (array) ($ids ?? [])),
            static fn(int $id): bool => $id > 0
        )));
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
