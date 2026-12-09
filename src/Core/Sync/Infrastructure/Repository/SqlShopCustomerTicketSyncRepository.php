<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Infrastructure\Security\ShopToCrmCorrelationOwnershipGuard;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Cross-tier SQL persistence adapter synchronizing unified Shop customer tickets, returns,
 * and conversation comments (`s_mod_tickets_records`, `s_mod_ticket_comments_records`, `s_mod_returns_records`)
 * with CRM (`c_mod_tickets_records`, `c_mod_comments_records`).
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopCustomerTicketSyncRepository
{
    private PanelShopTierConnectionPool $pool;

    public function __construct(
        PDO $pdo,
        ?PanelShopTierConnectionPool $pool = null
    ) {
        $this->pool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
    }

    public function getPool(): PanelShopTierConnectionPool
    {
        return $this->pool;
    }

    public function hasTable(string $tableName): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pool->pdoForTable($tableName), $tableName) !== [];
    }

    public function hasTicketSyncTables(): bool
    {
        return $this->hasTable(AppTier::shop()->moduleTable('tickets'))
            && $this->hasTable(AppTier::crm()->moduleTable('tickets'))
            && $this->hasTable(AppTier::crm()->moduleTable('companies'));
    }

    /** @return array<string, mixed>|null */
    public function findShopTicketById(int $shopTicketId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($shopTicketId <= 0 || !$this->hasTable(AppTier::shop()->moduleTable('tickets'))) {
            return null;
        }
        $stmt = $this->pool->shop()->prepare(
            'SELECT `id`, `ticket_no`, `crm_ticket_id`, `customer_id`, `company_id`, `crm_company_id`, '
            . '`requester_name`, `requester_email`, `requester_phone`, `subject`, `description`, `category`, '
            . '`ticket_type`, `ticket_status`, `priority`, `channel`, `order_id`, `crm_order_id`, `order_number`, '
            . '`contract_id`, `crm_contract_id`, `sold_item_id`, `crm_sold_item_id`, `preferred_resolution`, '
            . '`refund_iban`, `items_json`, `is_synced`, `special_access` '
            . "FROM `{$shopPrefix}mod_tickets_records` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $shopTicketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findShopTicketCommentWithParent(int $shopCommentId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (
            $shopCommentId <= 0
            || !$this->hasTable(AppTier::shop()->moduleTable('ticket_comments'))
            || !$this->hasTable(AppTier::shop()->moduleTable('tickets'))
        ) {
            return null;
        }
        $stmt = $this->pool->shop()->prepare(
            'SELECT c.`id`, c.`ticket_id`, c.`crm_comment_id`, c.`content`, c.`author_display_name`, '
            . 'c.`is_synced`, t.`crm_ticket_id`, t.`requester_email`, t.`requester_name`, t.`crm_company_id` '
            . "FROM `{$shopPrefix}mod_ticket_comments_records` c "
            . "INNER JOIN `{$shopPrefix}mod_tickets_records` t ON t.`id` = c.`ticket_id` "
            . 'WHERE c.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $shopCommentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findShopReturnWithOrder(int $returnId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($returnId <= 0 || !$this->hasTable(AppTier::shop()->moduleTable('returns'))) {
            return null;
        }
        $rCols = SqlTableSchemaHelper::getTableColumns($this->pool->shop(), AppTier::shop()->moduleTable('returns'));
        $crmCol = isset($rCols['crm_ticket_id']) ? 'r.`crm_ticket_id`' : 'NULL AS `crm_ticket_id`';
        $stmt = $this->pool->shop()->prepare(
            "SELECT r.`id`, r.`return_number`, r.`order_id`, r.`customer_id`, {$crmCol}, r.`guest_email`, "
            . 'r.`status`, r.`refund_payout_method`, r.`iban`, r.`return_reason`, r.`total_refund_gross`, '
            . 'o.`order_number`, o.`crm_order_id`, o.`company_id`, cnt.`email` AS `customer_email` '
            . "FROM `{$shopPrefix}mod_returns_records` r "
            . "LEFT JOIN `{$shopPrefix}mod_orders_records` o ON o.`id` = r.`order_id` "
            . "LEFT JOIN `{$shopPrefix}mod_contacts_records` cnt ON cnt.`id` = o.`contact_id` "
            . 'WHERE r.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $returnId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findCrmTicketIdByNumber(string $ticketNo): ?int
    {
        $crmPrefix = AppTier::crm()->prefix();
        if ($ticketNo === '' || !$this->hasTable(AppTier::crm()->moduleTable('tickets'))) {
            return null;
        }
        $stmt = $this->pool->crm()->prepare(
            "SELECT `id` FROM `{$crmPrefix}mod_tickets_records` WHERE `ticket_no` = :no LIMIT 1"
        );
        $stmt->execute([':no' => $ticketNo]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    public function findCrmTicketIdByShopTicketId(int $shopTicketId): ?int
    {
        return ShopToCrmCorrelationOwnershipGuard::findCrmTicketIdByShopTicketId($this->pool->crm(), $shopTicketId);
    }

    public function isCrmTicketOwnedByShopSource(
        int $crmTicketId, int $shopTicketId, string $ticketNo, int $crmCompanyId, bool $alreadyMapped
    ): bool {
        return ShopToCrmCorrelationOwnershipGuard::isCrmTicketOwnedByShopSource(
            $this->pool->crm(), $crmTicketId, $shopTicketId, $ticketNo, $crmCompanyId, $alreadyMapped
        );
    }

    /** @return array<string, mixed>|null */
    public function findShopCompanyRow(?int $shopCompanyId, ?int $orderId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $shopOrdersTable = AppTier::shop()->moduleTable('orders');
        if (!$this->hasTable(AppTier::shop()->moduleTable('companies'))) {
            return null;
        }
        $shopPdo = $this->pool->shop();
        $found = null;
        if ($shopCompanyId !== null && $shopCompanyId > 0) {
            $stmt = $shopPdo->prepare(
                'SELECT `id`, `crm_company_id`, `company_name`, `vat_id` '
                . "FROM `{$shopPrefix}mod_companies_records` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $shopCompanyId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $found = is_array($row) ? $row : null;
        }
        if ($found === null && $orderId !== null && $orderId > 0 && $this->hasTable($shopOrdersTable)) {
            $stmt = $shopPdo->prepare(
                'SELECT c.`id`, c.`crm_company_id`, c.`company_name`, c.`vat_id` '
                . "FROM `{$shopPrefix}mod_orders_records` o "
                . "INNER JOIN `{$shopPrefix}mod_companies_records` c ON c.`id` = o.`company_id` "
                . 'WHERE o.`id` = :oid LIMIT 1'
            );
            $stmt->execute([':oid' => $orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $found = is_array($row) ? $row : null;
        }

        return $found;
    }

    /** @param array<string, mixed> $data */
    public function upsertCrmTicket(array $data, ?int $existingCrmId = null): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmPdo = $this->pool->crm();
        $cols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('tickets'));
        if ($existingCrmId !== null && $existingCrmId > 0) {
            $crmPdo->prepare(
                "UPDATE `{$crmPrefix}mod_tickets_records` SET `subject` = :subj, `description` = :descr, "
                . '`priority` = :prio, `category` = :cat WHERE `id` = :id AND `special_access` = 1'
            )->execute([
                ':subj'  => $data['subject'],
                ':descr' => $data['description'],
                ':prio'  => $data['priority'],
                ':cat'   => $data['category'],
                ':id'    => $existingCrmId,
            ]);
            return $existingCrmId;
        }

        $payload = [
            'ticket_no'          => $data['ticket_no'],
            'subject'            => $data['subject'],
            'ticket_type'        => $data['ticket_type'],
            'ticket_status'      => $data['ticket_status'],
            'category'           => $data['category'],
            'priority'           => $data['priority'],
            'company_id'         => $data['company_id'],
            'contract_id'        => $data['contract_id'] ?? null,
            'sold_item_id'       => $data['sold_item_id'] ?? null,
            'shop_ticket_id'     => $data['shop_ticket_id'] ?? null,
            'channel'            => 'portal',
            'first_response_due' => $data['first_response_due'] ?? null,
            'resolution_due'     => $data['resolution_due'] ?? null,
            'sla_status'         => 'within_sla',
            'description'        => $data['description'],
            'is_sync_enabled'    => 1,
            'is_shared'          => 1,
            'created_by'         => $data['owner'],
            'owner'              => $data['owner'],
            'special_access'     => 1,
        ];
        $filtered = array_intersect_key($payload, $cols);
        $colNames = '`' . implode('`, `', array_keys($filtered)) . '`';
        $placeholders = ':' . implode(', :', array_keys($filtered));
        $params = [];
        foreach ($filtered as $k => $v) {
            $params[':' . $k] = $v;
        }
        $crmPdo->prepare("INSERT INTO `{$crmPrefix}mod_tickets_records` ({$colNames}) VALUES ({$placeholders})")
            ->execute($params);

        return (int) $crmPdo->lastInsertId();
    }

    public function attachCrmRequesterContact(int $crmTicketId, ?int $crmContactId): void
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmRelationTicketsContactsRecordsTable = AppTier::crm()->relationTable('tickets_contacts_records');
        if ($crmTicketId <= 0 || $crmContactId === null || !$this->hasTable($crmRelationTicketsContactsRecordsTable)) {
            return;
        }
        $driver = (string) $this->pool->crm()->getAttribute(PDO::ATTR_DRIVER_NAME);
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $this->pool->crm()->prepare(
            "{$verb} `{$crmPrefix}rel_tickets_contacts_records` (`ticket_id`, `contact_id`, `role`) "
            . "VALUES (:tid, :cid, 'requester')"
        )->execute([':tid' => $crmTicketId, ':cid' => $crmContactId]);
    }

    public function markShopTicketSynced(int $shopTicketId, int $crmTicketId, ?int $crmCompanyId): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        $this->pool->shop()->prepare(
            "UPDATE `{$shopPrefix}mod_tickets_records` SET `crm_ticket_id` = :cid, "
            . '`crm_company_id` = COALESCE(:ccmp, `crm_company_id`), `is_synced` = 1 WHERE `id` = :id'
        )->execute([':cid' => $crmTicketId, ':ccmp' => $crmCompanyId, ':id' => $shopTicketId]);
    }

    public function linkShopReturnToCrmTicket(int $returnId, int $crmTicketId, string $ticketNo): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pool->shop(), AppTier::shop()->moduleTable('returns'));
        if (!isset($cols['crm_ticket_id'])) {
            return;
        }
        $this->pool->shop()->prepare(
            "UPDATE `{$shopPrefix}mod_returns_records` SET `crm_ticket_id` = :cid, `ticket_no` = :tno WHERE `id` = :id"
        )->execute([':cid' => $crmTicketId, ':tno' => $ticketNo, ':id' => $returnId]);
    }

    /** @param array<string, mixed> $data */
    public function insertCrmCustomerCommentAndWakeTicket(array $data): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $crmPdo = $this->pool->crm();
        $cols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('comments'));
        $crmTicketId = (int) $data['crm_ticket_id'];
        $payload = [
            'content'             => (string) $data['content'],
            'target_module'       => 'tickets',
            'target_record_id'    => $crmTicketId,
            'ticket_id'           => $crmTicketId,
            'subprocess_ref'      => 'tickets:' . $crmTicketId,
            'company_id'          => $data['company_id'] ?? null,
            'contact_id'          => $data['contact_id'] ?? null,
            'author_display_name' => (string) ($data['author_display_name'] ?? 'Customer'),
            'author_origin_type'  => 'shop_customer',
            'is_sync_enabled'     => 1,
            'owner'               => (int) ($data['owner'] ?? 1),
            'created_by'          => (int) ($data['owner'] ?? 1),
            'special_access'      => 1,
        ];
        $filtered = array_intersect_key($payload, $cols);
        $colNames = '`' . implode('`, `', array_keys($filtered)) . '`';
        $placeholders = ':' . implode(', :', array_keys($filtered));
        $params = [];
        foreach ($filtered as $k => $v) {
            $params[':' . $k] = $v;
        }
        $crmPdo->prepare("INSERT INTO `{$crmPrefix}mod_comments_records` ({$colNames}) VALUES ({$placeholders})")
            ->execute($params);
        $crmCommentId = (int) $crmPdo->lastInsertId();

        $tCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('tickets'));
        $slaWakeSql = isset($tCols['sla_is_paused'])
            ? ", `sla_is_paused` = 0, `sla_paused_at` = NULL, "
              . "`sla_status` = CASE WHEN `sla_status` = 'paused' THEN 'within_sla' ELSE `sla_status` END"
            : '';
        $crmPdo->prepare(
            "UPDATE `{$crmPrefix}mod_tickets_records` "
            . "SET `ticket_status` = CASE WHEN `ticket_status` IN ('awaiting_response', 'pending', "
            . "'pending_reminder', 'pending_auto_close_success', 'pending_auto_close_unsuccessful', 'closed') "
            . "THEN 'in_progress' ELSE `ticket_status` END{$slaWakeSql} WHERE `id` = :tid"
        )->execute([':tid' => $crmTicketId]);

        return $crmCommentId;
    }

    public function markShopCommentSynced(int $shopCommentId, int $crmCommentId): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        $this->pool->shop()->prepare(
            "UPDATE `{$shopPrefix}mod_ticket_comments_records` SET `crm_comment_id` = :cid, `is_synced` = 1 "
                . "WHERE `id` = :id"
        )->execute([':cid' => $crmCommentId, ':id' => $shopCommentId]);
    }

    /**
     * @return array{tickets: list<int>, comments: list<int>, returns: list<int>, complaints: list<int>}
     */
    public function fetchUnsyncedIdsBatch(int $limit = 50): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $lim = max(1, min(200, $limit));
        $shopPdo = $this->pool->shop();
        $out = ['tickets' => [], 'comments' => [], 'returns' => [], 'complaints' => []];
        if ($this->hasTable(AppTier::shop()->moduleTable('tickets'))) {
            $s = $shopPdo->prepare(
                "SELECT `id` FROM `{$shopPrefix}mod_tickets_records` "
                . 'WHERE (`crm_ticket_id` IS NULL OR `is_synced` = 0) AND COALESCE(`special_access`, 1) = 1 '
                . 'ORDER BY `id` ASC LIMIT :lim'
            );
            $s->bindValue(':lim', $lim, PDO::PARAM_INT);
            $s->execute();
            $out['tickets'] = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        }
        if ($this->hasTable(AppTier::shop()->moduleTable('ticket_comments'))) {
            $s = $shopPdo->prepare(
                "SELECT `id` FROM `{$shopPrefix}mod_ticket_comments_records` "
                . 'WHERE (`crm_comment_id` IS NULL OR `is_synced` = 0) AND COALESCE(`special_access`, 1) = 1 '
                . 'ORDER BY `id` ASC LIMIT :lim'
            );
            $s->bindValue(':lim', $lim, PDO::PARAM_INT);
            $s->execute();
            $out['comments'] = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        }
        $out['returns'] = $this->fetchUnsyncedTableIds(AppTier::shop()->moduleTable('returns'), $lim);
        $out['complaints'] = $this->fetchUnsyncedTableIds(AppTier::shop()->moduleTable('complaints'), $lim);

        return $out;
    }

    /** @return list<int> */
    private function fetchUnsyncedTableIds(string $table, int $limit): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pool->shop(), $table);
        if (!isset($cols['crm_ticket_id'])) {
            return [];
        }
        $stmt = $this->pool->shop()->prepare(
            "SELECT `id` FROM `{$table}` WHERE (`crm_ticket_id` IS NULL OR `crm_ticket_id` = 0) "
            . 'AND COALESCE(`special_access`, 1) = 1 ORDER BY `id` ASC LIMIT :lim'
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
