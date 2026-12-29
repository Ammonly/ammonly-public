<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Tier-isolated PDO repository for CMS RMA Complaint <-> Workspace Ticket (`#50`) sync.
 *
 * Uses `SqlTableSchemaHelper` metadata checks and natural business keys (`ticket_no`, `vat_id`)
 * with zero cross-tier physical foreign-key columns or raw schema catalog probes.
 */
final readonly class SqlCmsComplaintTicketSyncRepository
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    private static function workspaceTicketsTable(): string
    {
        return AppTier::workspace()->moduleTable('tickets');
    }

    private static function cmsComplaintsTable(): string
    {
        return AppTier::cms()->moduleTable('complaints');
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function hasWorkspaceTicketsAndCompaniesTables(): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, self::workspaceTicketsTable())
            && SqlTableSchemaHelper::tableExists($this->pdo, AppTier::workspace()->moduleTable('companies'));
    }

    public function hasWorkspaceTicketsTable(): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, self::workspaceTicketsTable());
    }

    public function hasSyncIdentityMapTable(): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, AppTier::panel()->coreTable('sync_identity_map'));
    }

    /** @return ?array<string, mixed> */
    public function fetchCmsComplaintPayloadById(int $complaintId): ?array
    {
        $ordersTbl = AppTier::cms()->moduleTable('orders');
        if ($complaintId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, self::cmsComplaintsTable())) {
            return null;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::cmsComplaintsTable());
        $numCol = isset($cols['complaint_number']) ? 'complaint_number' : 'rma_number';
        $solCol = isset($cols['resolution_type']) ? 'resolution_type' : 'preferred_solution';
        $contactCols = isset($cols['contact_email'])
            ? 'c.`contact_person`, c.`contact_email`, c.`contact_phone`, '
            : 'NULL AS `contact_person`, NULL AS `contact_email`, NULL AS `contact_phone`, ';
        $stmt = $this->pdo->prepare(
            "SELECT c.`id` AS `complaint_id`, c.`{$numCol}` AS `rma_number`, c.`order_id`, c.`customer_id`, "
            . $contactCols
            . "c.`{$solCol}` AS `preferred_solution`, c.`defect_description`, o.`order_number` "
            . 'FROM `' . self::cmsComplaintsTable() . '` c '
            . "LEFT JOIN `{$ordersTbl}` o ON o.`id` = c.`order_id` "
            . 'WHERE c.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $complaintId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $row['items'] = $this->fetchCmsComplaintItems($complaintId);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function fetchCmsComplaintItems(int $complaintId): array
    {
        $itemsTbl = AppTier::cms()->moduleTable('complaint_items');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $itemsTbl)) {
            return [];
        }
        $ciCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $itemsTbl);
        $sel = isset($ciCols['product_name'])
            ? '`order_item_id`, `product_name`, `sku`, `quantity`, `serial_number`'
            : "`order_item_id`, '' AS `product_name`, '' AS `sku`, `quantity`, `serial_number`";
        $stmt = $this->pdo->prepare("SELECT {$sel} FROM `{$itemsTbl}` WHERE `complaint_id` = :cid");
        $stmt->execute([':cid' => $complaintId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findWorkspaceTicketIdByNumber(string $ticketNo): ?int
    {
        if ($ticketNo === '' || !$this->hasWorkspaceTicketsTable()) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `' . self::workspaceTicketsTable() . '` WHERE `ticket_no` = :tno LIMIT 1'
        );
        $stmt->execute([':tno' => $ticketNo]);
        $id = (int) $stmt->fetchColumn();

        return $id > 0 ? $id : null;
    }

    /** @param array<string, mixed> $params */
    public function insertWorkspaceComplaintTicket(array $params): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO `' . self::workspaceTicketsTable() . '` '
            . '(`ticket_no`, `subject`, `ticket_type`, `ticket_status`, `category`, `priority`, '
            . '`company_id`, `channel`, `description`, `is_sync_enabled`, `created_by`, `owner`, `special_access`) '
            . 'VALUES (:tno, :subj, :type, :stat, :cat, :prio, :cmp, :chan, :descr, 1, :cby, :own, 1)'
        );
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function attachRequesterContact(int $ticketId, ?int $contactId): void
    {
        $relTbl = AppTier::workspace()->relationTable('tickets_contacts_records');
        if ($contactId === null || $contactId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $relTbl)) {
            return;
        }
        $verb = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';
        $this->pdo->prepare(
            "{$verb} `{$relTbl}` (`ticket_id`, `contact_id`, `role`) VALUES (:tid, :cid, 'requester')"
        )->execute([':tid' => $ticketId, ':cid' => $contactId]);
    }

    public function linkTicketNumberOnComplaint(int $complaintId, string $ticketNo): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::cmsComplaintsTable());
        if ($complaintId <= 0 || $ticketNo === '' || !isset($cols['ticket_no'])) {
            return;
        }
        $this->pdo->prepare(
            'UPDATE `' . self::cmsComplaintsTable() . '` SET `ticket_no` = :tno WHERE `id` = :id'
        )->execute([':tno' => $ticketNo, ':id' => $complaintId]);
    }

    /**
     * @param list<string> $ticketNos
     * @return array<string, array<string, mixed>>
     */
    public function fetchTicketsByNumbers(array $ticketNos): array
    {
        if ($ticketNos === [] || !$this->hasWorkspaceTicketsTable()) {
            return [];
        }
        $placeholders = [];
        $params = [];
        foreach ($ticketNos as $idx => $tno) {
            $key = ':t' . $idx;
            $placeholders[] = $key;
            $params[$key] = $tno;
        }
        $inSql = implode(', ', $placeholders);

        return $this->queryTicketsByNo(self::workspaceTicketsTable(), $inSql, $params);
    }

    /** @return ?array<string, mixed> */
    public function findLinkedWorkspaceTicket(int $wsId, string $ticketNo): ?array
    {
        if (($wsId <= 0 && $ticketNo === '') || !$this->hasWorkspaceTicketsTable()) {
            return null;
        }
        $where = $wsId > 0 ? '`id` = :val' : '`ticket_no` = :val';
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `ticket_no`, `ticket_status`, `resolution_code`, `resolution_comment` '
            . 'FROM `' . self::workspaceTicketsTable() . "` WHERE {$where} AND `special_access` != 3 LIMIT 1"
        );
        $stmt->execute([':val' => $wsId > 0 ? $wsId : $ticketNo]);
        $found = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($found) ? $found : null;
    }

    /** @return ?array<string, mixed> */
    public function findCmsOrderCompanyRow(int $orderId): ?array
    {
        $ordersTbl = AppTier::cms()->moduleTable('orders');
        $companiesTbl = AppTier::cms()->moduleTable('companies');
        $orderCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTbl);
        $cmpCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $companiesTbl);
        $nameCol = match (true) {
            isset($cmpCols['company_name']) => 'company_name',
            isset($cmpCols['name'])         => 'name',
            default                         => null,
        };
        if ($orderId <= 0 || !isset($orderCols['company_id']) || $nameCol === null) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT c.`id`, c.`{$nameCol}` AS `cmp_name`, c.`vat_id` "
            . "FROM `{$ordersTbl}` o "
            . "INNER JOIN `{$companiesTbl}` c ON c.`id` = o.`company_id` "
            . 'WHERE o.`id` = :oid LIMIT 1'
        );
        $stmt->execute([':oid' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function fetchFirstWorkspaceCompanyId(): ?int
    {
        $wsCompaniesTbl = AppTier::workspace()->moduleTable('companies');
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $wsCompaniesTbl)) {
            return null;
        }
        $stmt = $this->pdo->query("SELECT `id` FROM `{$wsCompaniesTbl}` ORDER BY `id` ASC LIMIT 1");
        $id = $stmt !== false ? (int) $stmt->fetchColumn() : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * @param array<string, string> $params
     * @return array<string, array<string, mixed>>
     */
    private function queryTicketsByNo(string $table, string $inSql, array $params): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `ticket_no`, `ticket_status`, `resolution_comment`, `updated_at` '
            . "FROM `{$table}` WHERE `ticket_no` IN ({$inSql}) AND `special_access` != 3"
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['workspace_id'] = (int) $row['id'];
            $out[(string) $row['ticket_no']] = $row;
        }

        return $out;
    }
}
