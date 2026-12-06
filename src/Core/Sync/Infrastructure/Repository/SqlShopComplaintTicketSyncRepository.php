<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Tier-isolated PDO repository for Storefront RMA Complaint <-> CRM/Helpdesk Ticket (`#50/#2050`) sync.
 *
 * Uses `PanelShopTierConnectionPool` and `information_schema.tables` checks so `usr_shop` never
 * executes cross-tier `SHOW COLUMNS` or DML against `c_*`, `h_*`, or `p_*` tables.
 */
final class SqlShopComplaintTicketSyncRepository
{
    /** @var array<string, bool> */
    private array $tableCache = [];

    private readonly PanelShopTierConnectionPool $pool;

    public function __construct(
        PDO $pdo,
        ?PanelShopTierConnectionPool $pool = null
    ) {
        $this->pool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
    }

    private static function crmTicketsTable(): string
    {
        return AppTier::crm()->moduleTable('tickets');
    }

    private static function hdTicketsTable(): string
    {
        return AppTier::helpdesk()->moduleTable('tickets');
    }

    private static function shopComplaintsTable(): string
    {
        return AppTier::shop()->moduleTable('complaints');
    }

    public function getPool(): PanelShopTierConnectionPool
    {
        return $this->pool;
    }

    public function hasCrmTicketsAndCompaniesTables(): bool
    {
        return $this->tableExists(self::crmTicketsTable())
            && $this->tableExists(AppTier::crm()->moduleTable('companies'));
    }

    public function hasCrmTicketsTable(): bool
    {
        return $this->tableExists(self::crmTicketsTable());
    }

    public function hasHelpdeskTicketsTable(): bool
    {
        return $this->tableExists(self::hdTicketsTable());
    }

    public function hasSyncIdentityMapTable(): bool
    {
        return $this->tableExists(AppTier::panel()->coreTable('sync_identity_map'));
    }

    /** @return ?array<string, mixed> */
    public function fetchShopComplaintPayloadById(int $complaintId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($complaintId <= 0 || !$this->tableExists(self::shopComplaintsTable())) {
            return null;
        }
        $shopPdo = $this->pool->shop();
        $cols = SqlTableSchemaHelper::getTableColumns($shopPdo, self::shopComplaintsTable());
        $numCol = isset($cols['complaint_number']) ? 'complaint_number' : 'rma_number';
        $solCol = isset($cols['resolution_type']) ? 'resolution_type' : 'preferred_solution';
        $contactCols = isset($cols['contact_email'])
            ? 'c.`contact_person`, c.`contact_email`, c.`contact_phone`, '
            : "NULL AS `contact_person`, NULL AS `contact_email`, NULL AS `contact_phone`, ";
        $stmt = $shopPdo->prepare(
            "SELECT c.`id` AS `complaint_id`, c.`{$numCol}` AS `rma_number`, c.`order_id`, c.`customer_id`, "
            . $contactCols
            . "c.`{$solCol}` AS `preferred_solution`, c.`defect_description`, o.`order_number` "
            . 'FROM `' . self::shopComplaintsTable() . '` c '
            . "LEFT JOIN `{$shopPrefix}mod_orders_records` o ON o.`id` = c.`order_id` "
            . 'WHERE c.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $complaintId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['items'] = $this->fetchShopComplaintItems($complaintId);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function fetchShopComplaintItems(int $complaintId): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->tableExists(AppTier::shop()->moduleTable('complaint_items'))) {
            return [];
        }
        $shopPdo = $this->pool->shop();
        $ciCols = SqlTableSchemaHelper::getTableColumns($shopPdo, AppTier::shop()->moduleTable('complaint_items'));
        $sel = isset($ciCols['product_name'])
            ? '`order_item_id`, `product_name`, `sku`, `quantity`, `serial_number`'
            : "`order_item_id`, '' AS `product_name`, '' AS `sku`, `quantity`, `serial_number`";
        $stmt = $shopPdo->prepare(
            "SELECT {$sel} FROM `{$shopPrefix}mod_complaint_items_records` WHERE `complaint_id` = :cid"
        );
        $stmt->execute([':cid' => $complaintId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findCrmTicketIdByNumber(string $ticketNo): ?int
    {
        $stmt = $this->pool->crm()->prepare(
            'SELECT `id` FROM `' . self::crmTicketsTable() . '` WHERE `ticket_no` = :tno LIMIT 1'
        );
        $stmt->execute([':tno' => $ticketNo]);
        $id = (int) $stmt->fetchColumn();

        return $id > 0 ? $id : null;
    }

    /** @param array<string, mixed> $params */
    public function insertCrmComplaintTicket(array $params): int
    {
        $crmPdo = $this->pool->crm();
        $stmt = $crmPdo->prepare(
            'INSERT INTO `' . self::crmTicketsTable() . '` '
            . '(`ticket_no`, `subject`, `ticket_type`, `ticket_status`, `category`, `priority`, '
            . '`company_id`, `channel`, `description`, `is_sync_enabled`, `created_by`, `owner`, `special_access`) '
            . 'VALUES (:tno, :subj, :type, :stat, :cat, :prio, :cmp, :chan, :descr, 1, :cby, :own, 1)'
        );
        $stmt->execute($params);

        return (int) $crmPdo->lastInsertId();
    }

    public function attachRequesterContact(int $ticketId, ?int $contactId): void
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmRelationTicketsContactsRecordsTable = AppTier::crm()->relationTable('tickets_contacts_records');
        if ($contactId === null || $contactId <= 0 || !$this->tableExists($crmRelationTicketsContactsRecordsTable)) {
            return;
        }
        $crmPdo = $this->pool->crm();
        $verb = (string) $crmPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';
        $crmPdo->prepare(
            "{$verb} `{$crmPrefix}rel_tickets_contacts_records` (`ticket_id`, `contact_id`, `role`) "
            . "VALUES (:tid, :cid, 'requester')"
        )->execute([':tid' => $ticketId, ':cid' => $contactId]);
    }

    public function linkHelpdeskTicketIdOnComplaint(int $complaintId, string $ticketNo): void
    {
        $stmt = $this->pool->helpdesk()->prepare(
            'SELECT `id` FROM `' . self::hdTicketsTable() . '` WHERE `ticket_no` = :tno LIMIT 1'
        );
        $stmt->execute([':tno' => $ticketNo]);
        $hdId = (int) $stmt->fetchColumn();
        $shopPdo = $this->pool->shop();
        $cols = SqlTableSchemaHelper::getTableColumns($shopPdo, self::shopComplaintsTable());
        if ($hdId > 0 && isset($cols['helpdesk_ticket_id'])) {
            $shopPdo->prepare(
                'UPDATE `' . self::shopComplaintsTable() . '` SET `helpdesk_ticket_id` = :hid WHERE `id` = :id'
            )->execute([':hid' => $hdId, ':id' => $complaintId]);
        }
    }

    public function linkCrmTicketOnComplaint(int $complaintId, int $ticketId, string $ticketNo): void
    {
        $shopPdo = $this->pool->shop();
        $cols = SqlTableSchemaHelper::getTableColumns($shopPdo, self::shopComplaintsTable());
        if (isset($cols['crm_ticket_id']) && isset($cols['ticket_no'])) {
            $shopPdo->prepare(
                'UPDATE `' . self::shopComplaintsTable() . '` '
                . 'SET `crm_ticket_id` = :tid, `ticket_no` = :tno WHERE `id` = :id'
            )->execute([':tid' => $ticketId, ':tno' => $ticketNo, ':id' => $complaintId]);
        }
    }

    /**
     * @param list<string> $ticketNos
     * @return array<string, array<string, mixed>>
     */
    public function fetchTicketsByNumbers(array $ticketNos): array
    {
        $placeholders = [];
        $params = [];
        foreach ($ticketNos as $idx => $tno) {
            $key = ':t' . $idx;
            $placeholders[] = $key;
            $params[$key] = $tno;
        }
        $inSql = implode(', ', $placeholders);
        $map = $this->queryTicketsByNo(self::crmTicketsTable(), $inSql, $params);
        if ($this->hasHelpdeskTicketsTable()) {
            foreach ($this->queryTicketsByNo(self::hdTicketsTable(), $inSql, $params) as $tno => $hdRow) {
                $prev = $map[$tno] ?? null;
                if ($prev === null || (string) ($hdRow['updated_at'] ?? '') >= (string) ($prev['updated_at'] ?? '')) {
                    $hdRow['crm_id'] = (int) ($prev['crm_id'] ?? 0);
                    $map[$tno] = $hdRow;
                }
            }
        }

        return $map;
    }

    /** @return ?array<string, mixed> */
    public function findLinkedCrmTicket(int $crmId, string $ticketNo): ?array
    {
        if ($crmId <= 0 && $ticketNo === '') {
            return null;
        }
        $where = $crmId > 0 ? '`id` = :val' : '`ticket_no` = :val';
        $stmt = $this->pool->crm()->prepare(
            'SELECT `id`, `ticket_no`, `ticket_status`, `resolution_code`, `resolution_comment` '
            . 'FROM `' . self::crmTicketsTable() . "` WHERE {$where} AND `special_access` != 3 LIMIT 1"
        );
        $stmt->execute([':val' => $crmId > 0 ? $crmId : $ticketNo]);
        $found = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($found) ? $found : null;
    }

    /** @return ?array<string, mixed> */
    public function findShopOrderCompanyRow(int $orderId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $shopPdo = $this->pool->shop();
        $orderCols = SqlTableSchemaHelper::getTableColumns($shopPdo, AppTier::shop()->moduleTable('orders'));
        $shopCmpCols = SqlTableSchemaHelper::getTableColumns($shopPdo, AppTier::shop()->moduleTable('companies'));
        $nameCol = match (true) {
            isset($shopCmpCols['company_name']) => 'company_name',
            isset($shopCmpCols['name'])         => 'name',
            default                             => null,
        };
        if ($orderId <= 0 || !isset($orderCols['company_id']) || $nameCol === null) {
            return null;
        }
        $stmt = $shopPdo->prepare(
            "SELECT c.`id`, c.`crm_company_id`, c.`{$nameCol}` AS `cmp_name`, c.`vat_id` "
            . "FROM `{$shopPrefix}mod_orders_records` o "
            . "INNER JOIN `{$shopPrefix}mod_companies_records` c ON c.`id` = o.`company_id` "
            . 'WHERE o.`id` = :oid LIMIT 1'
        );
        $stmt->execute([':oid' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function fetchFirstCrmCompanyId(): ?int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $stmt = $this->pool->crm()->query("SELECT `id` FROM `{$crmPrefix}mod_companies_records` ORDER BY `id` ASC "
            . "LIMIT 1");
        $id = $stmt !== false ? (int) $stmt->fetchColumn() : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * @param array<string, string> $params
     * @return array<string, array<string, mixed>>
     */
    private function queryTicketsByNo(string $table, string $inSql, array $params): array
    {
        $stmt = $this->pool->pdoForTable($table)->prepare(
            'SELECT `id`, `ticket_no`, `ticket_status`, `resolution_comment`, `updated_at` '
            . "FROM `{$table}` WHERE `ticket_no` IN ({$inSql}) AND `special_access` != 3"
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['crm_id'] = (int) $row['id'];
            $out[(string) $row['ticket_no']] = $row;
        }

        return $out;
    }

    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableCache)) {
            return $this->tableCache[$table];
        }
        $targetPdo = $this->pool->pdoForTable($table);
        $isSqlite = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1';
        $stmt = $targetPdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $this->tableCache[$table] = ($stmt->fetchColumn() !== false);
    }
}
