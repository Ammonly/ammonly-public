<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * PDO repository for Customer Portal 2.0 ERP bridge (`#99 Digitals`, `#92 SoldItems`, `#51 Contracts`,
 * `#75 Projects`, `#84 Calendar`, Smart Reorder) and Customer Address Book (`s_mod_customer_addresses_records`).
 */
final readonly class SqlShopPortalErpRepository
{
    private const string ORDERS_TABLE = 's_mod_orders_records';
    private const string CALENDAR_TABLE = 's_mod_calendar_appointments_records';
    private const string SOLD_ITEMS_TABLE = 's_mod_sold_items_records';
    private const string CONTRACTS_TABLE = 's_mod_contracts_records';
    private const string PROJECTS_TABLE = 's_mod_projects_records';
    private const string SQL_FROM_OPEN = 'FROM `';
    private const string SQL_UPD_OPEN = 'UPDATE `';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function countCustomerOrders(int $customerId): int
    {
        if ($customerId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE) === []) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM `' . self::ORDERS_TABLE . '` WHERE `user_id` = :uid AND `special_access` = 1'
        );
        $stmt->execute([':uid' => $customerId]);

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    public function hasCustomerOrder(int $orderId, int $customerId): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE);
        $access = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `' . self::ORDERS_TABLE . "` WHERE `id` = :oid AND `user_id` = :uid{$access} LIMIT 1"
        );
        $stmt->execute([':oid' => $orderId, ':uid' => $customerId]);

        return (bool) $stmt->fetchColumn();
    }

    public function cancelUnpaidCustomerOrder(int $orderId, int $customerId): bool
    {
        return (new SqlShopOrderCancellationRepository($this->pdo))
            ->cancelUnpaidCustomerOrder($orderId, $customerId);
    }

    /** @return list<array<string, mixed>> */
    public function fetchReorderItems(int $orderId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `item_type`, `product_id`, `variant_id`, `service_id`, `quantity` '
            . 'FROM `s_mod_order_items_records` WHERE `order_id` = :oid'
        );
        $stmt->execute([':oid' => $orderId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    public function fetchPaidDigitalDeliveries(int $customerId): array
    {
        if (
            $customerId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_digital_deliveries_records') === []
        ) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT d.`id`, d.`order_id`, o.`order_number`, d.`digital_name`, d.`license_key`, '
            . 'd.`download_url`, d.`download_count`, d.`expires_at`, d.`created_at` '
            . 'FROM `s_mod_digital_deliveries_records` d '
            . 'INNER JOIN `' . self::ORDERS_TABLE . '` o ON o.`id` = d.`order_id` '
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
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, self::SOLD_ITEMS_TABLE) === []) {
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
            self::SOLD_ITEMS_TABLE,
            '`id`, `crm_sold_item_id`, `sold_item_no`, `sold_item_name`, `item_type`, `status`, '
            . '`identifier`, `quantity`, `sold_date`, `expiry_date`, `order_id`, `crm_order_id`',
            $clauses, $params, 60
        );
    }

    /** @return list<array<string, mixed>> */
    public function fetchCompanyContracts(?int $crmCompanyId, ?int $shopCompanyId = null): array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, self::CONTRACTS_TABLE) === []) {
            return [];
        }
        [$clauses, $params] = $this->buildCompanyClauses($shopCompanyId, $crmCompanyId);
        return $clauses === [] ? [] : $this->queryScopedRows(
            self::CONTRACTS_TABLE,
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
        if (
            ($shopContractIds === [] && $crmContractIds === [])
            || SqlTableSchemaHelper::getTableColumns($this->pdo, self::PROJECTS_TABLE) === []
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
            self::PROJECTS_TABLE,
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
        return SqlTableSchemaHelper::getTableColumns($this->pdo, self::CALENDAR_TABLE) !== [];
    }

    public function hasAppointmentConflict(string $startStr, string $endStr): bool
    {
        return $this->hasConflictingAppointmentSlot($startStr, $endStr, '');
    }

    /** @param array<string, mixed> $params */
    public function insertServiceAppointment(array $params): int
    {
        $this->pdo->prepare(
            'INSERT INTO `' . self::CALENDAR_TABLE . '` (`c_uid`, `customer_id`, `company_id`, `crm_company_id`, '
            . '`order_id`, `service_id`, `subject`, `description`, `start_date`, `end_date`, `status`, '
            . '`hold_expires_at`, `special_access`) '
            . 'VALUES (:uid, :cust, :scid, :ccid, :oid, :sid, :subj, :desc, :st, :en, :status, :hold, 1)'
        )->execute($params);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $params */
    public function bookServiceAppointmentAtomic(string $startStr, string $endStr, array $params): ?int
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $isMysql = $driver === 'mysql';
        if (!$this->acquireAppointmentSlotLock($isMysql)) {
            return null;
        }
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            if ($this->hasConflictingAppointmentSlot($startStr, $endStr, $driver === 'sqlite' ? '' : ' FOR UPDATE')) {
                if ($ownTx) {
                    $this->pdo->rollBack();
                }
                return null;
            }
            $id = $this->insertServiceAppointment($params);
            if ($ownTx) {
                $this->pdo->commit();
            }

            return $id;
        } catch (\PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } finally {
            $this->releaseAppointmentSlotLock($isMysql);
        }
    }

    private function acquireAppointmentSlotLock(bool $isMysql): bool
    {
        if (!$isMysql) {
            return true;
        }
        $lockStmt = $this->pdo->query("SELECT GET_LOCK('ammonly_shop_appt_slot', 5)");

        return $lockStmt !== false && (int) $lockStmt->fetchColumn() === 1;
    }

    private function releaseAppointmentSlotLock(bool $isMysql): void
    {
        if (!$isMysql) {
            return;
        }
        try {
            $this->pdo->query("DO RELEASE_LOCK('ammonly_shop_appt_slot')");
        } catch (\PDOException $e) {
            error_log('[SqlShopPortalErpRepository] release lock error: ' . $e->getMessage());
        }
    }

    private function hasConflictingAppointmentSlot(string $startStr, string $endStr, string $forUpdate): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `' . self::CALENDAR_TABLE . '` '
            . "WHERE `special_access` = 1 AND `status` <> 'cancelled' "
            . "AND (`status` <> 'hold' OR `hold_expires_at` IS NULL OR `hold_expires_at` > :now) "
            . 'AND `start_date` < :end_dt AND `end_date` > :start_dt LIMIT 1' . $forUpdate
        );
        $stmt->execute([':now' => gmdate('Y-m-d H:i:s'), ':end_dt' => $endStr, ':start_dt' => $startStr]);

        return $stmt->fetchColumn() !== false;
    }

    public function cancelServiceAppointment(int $appointmentId): void
    {
        $this->pdo->prepare(
            self::SQL_UPD_OPEN . self::CALENDAR_TABLE . "` SET `status` = 'cancelled' WHERE `id` = :id"
        )->execute([':id' => $appointmentId]);
    }

    /** @return list<array<string, mixed>> */
    public function fetchUpcomingAppointments(int $customerId): array
    {
        if ($customerId <= 0 || !$this->isCalendarTableAvailable()) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_event_id`, `subject`, `start_date`, `end_date`, `status` '
            . 'FROM `' . self::CALENDAR_TABLE . '` '
            . "WHERE `customer_id` = :cid AND `status` <> 'cancelled' AND `special_access` = 1 "
            . 'ORDER BY `start_date` ASC LIMIT 20'
        );
        $stmt->execute([':cid' => $customerId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{0: list<int>, 1: list<int>} */
    public function fetchCustomerOrderIdPairs(int $customerId): array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, self::ORDERS_TABLE) === []) {
            return [[], []];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_order_id` FROM `' . self::ORDERS_TABLE . '` WHERE `user_id` = :uid'
        );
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
        return (new \App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bMembershipRepository($this->pdo))
            ->fetchVerifiedCustomerCompanyPair($customerId);
    }

    /** @return list<array<string, mixed>> */
    public function fetchCustomerAddresses(int $userId): array
    {
        return (new SqlShopCustomerAddressRepository($this->pdo))->fetchCustomerAddresses($userId);
    }

    /** @param array<string, mixed> $params */
    public function insertCustomerAddress(int $userId, int $isDefault, array $params): int
    {
        return (new SqlShopCustomerAddressRepository($this->pdo))->insertCustomerAddress($userId, $isDefault, $params);
    }

    /** @return ?array<string, mixed> */
    public function findShopCompanyByVatIds(string $cleanNip, string $digitsOnly): ?array
    {
        return (new SqlShopCustomerAddressRepository($this->pdo))->findShopCompanyByVatIds($cleanNip, $digitsOnly);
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
