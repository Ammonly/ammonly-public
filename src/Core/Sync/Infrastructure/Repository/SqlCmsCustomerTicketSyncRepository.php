<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Cross-tier SQL persistence adapter synchronizing unified CMS customer tickets, returns,
 * and conversation comments (`mod_tickets_records`, `mod_ticket_comments_records`, `mod_returns_records`)
 * with Workspace (`mod_tickets_records`, `mod_comments_records`) without cross-tier physical FK columns.
 */
final readonly class SqlCmsCustomerTicketSyncRepository
{
    private const string ACTIVE_ACCESS_SQL = 'AND COALESCE(`special_access`, 1) = 1 ';

    private SyncIdentityMapRepositoryInterface $identityMap;

    public function __construct(
        private PDO $pdo,
        ?SyncIdentityMapRepositoryInterface $identityMap = null,
    ) {
        $this->identityMap = $identityMap ?? new SqlSyncIdentityMapRepository($this->pdo);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    public function identityMap(): SyncIdentityMapRepositoryInterface
    {
        return $this->identityMap;
    }

    public function hasTable(string $tableName): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $tableName);
    }

    public function hasTicketSyncTables(): bool
    {
        return $this->hasTable(AppTier::cms()->moduleTable('tickets'))
            && $this->hasTable(AppTier::workspace()->moduleTable('tickets'))
            && $this->hasTable(AppTier::workspace()->moduleTable('companies'));
    }

    /** @return array<string, mixed>|null */
    public function findCmsTicketById(int $cmsTicketId): ?array
    {
        $ticketsTbl = AppTier::cms()->moduleTable('tickets');
        if ($cmsTicketId <= 0 || !$this->hasTable($ticketsTbl)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `ticket_no`, `customer_id`, `company_id`, `requester_name`, `requester_email`, '
            . '`requester_phone`, `subject`, `description`, `category`, `ticket_type`, `ticket_status`, '
            . '`priority`, `channel`, `order_id`, `order_number`, `contract_id`, `sold_item_id`, '
            . '`preferred_resolution`, `refund_iban`, `items_json`, `is_synced`, `special_access` '
            . "FROM `{$ticketsTbl}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $cmsTicketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $ticket
     * @return array<string, mixed>
     */
    public function enrichTicketWithWorkspaceAssetIds(array $ticket): array
    {
        $cmsContractId = !empty($ticket['contract_id']) ? (int) $ticket['contract_id'] : 0;
        if ($cmsContractId > 0) {
            $ticket['workspace_contract_id'] = $this->identityMap->resolveTargetId(
                'cms', 'cms_contracts', $cmsContractId, 'workspace', 'contracts'
            ) ?? $this->resolveNaturalAssetId('contracts', 'contract_no', $cmsContractId);
        }
        $cmsSoldItemId = !empty($ticket['sold_item_id']) ? (int) $ticket['sold_item_id'] : 0;
        if ($cmsSoldItemId > 0) {
            $ticket['workspace_sold_item_id'] = $this->identityMap->resolveTargetId(
                'cms', 'cms_sold_items', $cmsSoldItemId, 'workspace', 'sold_items'
            ) ?? $this->resolveNaturalAssetId('sold_items', 'sold_item_no', $cmsSoldItemId);
        }

        return $ticket;
    }

    private function resolveNaturalAssetId(string $mod, string $numCol, int $cmsRecordId): ?int
    {
        $cmsTbl = AppTier::cms()->moduleTable($mod);
        $wsTbl = AppTier::workspace()->moduleTable($mod);
        if (!$this->hasTable($cmsTbl) || !$this->hasTable($wsTbl)) {
            return null;
        }
        $src = $this->pdo->prepare("SELECT `{$numCol}` FROM `{$cmsTbl}` WHERE `id` = :id LIMIT 1");
        $src->execute([':id' => $cmsRecordId]);
        $num = trim((string) ($src->fetchColumn() ?: ''));
        if ($num === '') {
            return null;
        }
        $tgt = $this->pdo->prepare("SELECT `id` FROM `{$wsTbl}` WHERE `{$numCol}` = :no LIMIT 1");
        $tgt->execute([':no' => $num]);
        $wsId = (int) ($tgt->fetchColumn() ?: 0);

        return $wsId > 0 ? $wsId : null;
    }

    /** @return array<string, mixed>|null */
    public function findCmsTicketCommentWithParent(int $cmsCommentId): ?array
    {
        $commentsTbl = AppTier::cms()->moduleTable('ticket_comments');
        $ticketsTbl = AppTier::cms()->moduleTable('tickets');
        if ($cmsCommentId <= 0 || !$this->hasTable($commentsTbl) || !$this->hasTable($ticketsTbl)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT c.`id`, c.`ticket_id`, c.`content`, c.`author_display_name`, c.`is_synced`, '
            . 't.`ticket_no`, t.`company_id`, t.`order_id`, t.`requester_email`, t.`requester_name` '
            . "FROM `{$commentsTbl}` c INNER JOIN `{$ticketsTbl}` t ON t.`id` = c.`ticket_id` "
            . 'WHERE c.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $cmsCommentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findCmsReturnWithOrder(int $returnId): ?array
    {
        $returnsTbl = AppTier::cms()->moduleTable('returns');
        $ordersTbl = AppTier::cms()->moduleTable('orders');
        $contactsTbl = AppTier::cms()->moduleTable('contacts');
        if ($returnId <= 0 || !$this->hasTable($returnsTbl)) {
            return null;
        }
        $tnoCol = SqlTableSchemaHelper::hasColumn($this->pdo, $returnsTbl, 'ticket_no')
            ? 'r.`ticket_no`'
            : 'NULL AS `ticket_no`';
        $stmt = $this->pdo->prepare(
            "SELECT r.`id`, r.`return_number`, r.`order_id`, r.`customer_id`, {$tnoCol}, r.`guest_email`, "
            . 'r.`status`, r.`refund_payout_method`, r.`iban`, r.`return_reason`, r.`total_refund_gross`, '
            . 'o.`order_number`, o.`company_id`, cnt.`email` AS `customer_email` '
            . "FROM `{$returnsTbl}` r LEFT JOIN `{$ordersTbl}` o ON o.`id` = r.`order_id` "
            . "LEFT JOIN `{$contactsTbl}` cnt ON cnt.`id` = o.`contact_id` WHERE r.`id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $returnId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findWorkspaceTicketIdByNumber(string $ticketNo): ?int
    {
        $wsTicketsTbl = AppTier::workspace()->moduleTable('tickets');
        if ($ticketNo === '' || !$this->hasTable($wsTicketsTbl)) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT `id` FROM `{$wsTicketsTbl}` WHERE `ticket_no` = :no LIMIT 1");
        $stmt->execute([':no' => $ticketNo]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    public function isWorkspaceTicketOwnedByCmsSource(
        int $wsTicketId, int $cmsTicketId, string $ticketNo, int $wsCompanyId, bool $alreadyMapped
    ): bool {
        unset($cmsTicketId);
        $wsTicketsTbl = AppTier::workspace()->moduleTable('tickets');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $wsTicketsTbl);
        if ($wsTicketId <= 0 || $cols === []) {
            return false;
        }
        $shCol = isset($cols['is_shared']) ? ', `is_shared`' : ', 0 AS `is_shared`';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `ticket_no`, `company_id`, `special_access`{$shCol} "
            . "FROM `{$wsTicketsTbl}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $wsTicketId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $active = is_array($row) && (int) ($row['special_access'] ?? 0) === 1;

        return $active && (
            $alreadyMapped
            || ((int) ($row['is_shared'] ?? 0) === 1
                && (string) ($row['ticket_no'] ?? '') === $ticketNo
                && (int) ($row['company_id'] ?? 0) === $wsCompanyId)
        );
    }

    /** @return array<string, mixed>|null */
    public function findCmsCompanyRow(?int $cmsCompanyId, ?int $orderId): ?array
    {
        $companiesTbl = AppTier::cms()->moduleTable('companies');
        $ordersTbl = AppTier::cms()->moduleTable('orders');
        if (!$this->hasTable($companiesTbl)) {
            return null;
        }
        $found = null;
        if ($cmsCompanyId !== null && $cmsCompanyId > 0) {
            $stmt = $this->pdo->prepare(
                "SELECT `id`, `company_name`, `vat_id` FROM `{$companiesTbl}` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $cmsCompanyId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $found = is_array($row) ? $row : null;
        }
        if ($found === null && $orderId !== null && $orderId > 0 && $this->hasTable($ordersTbl)) {
            $stmt = $this->pdo->prepare(
                'SELECT c.`id`, c.`company_name`, c.`vat_id` '
                . "FROM `{$ordersTbl}` o INNER JOIN `{$companiesTbl}` c ON c.`id` = o.`company_id` "
                . 'WHERE o.`id` = :oid LIMIT 1'
            );
            $stmt->execute([':oid' => $orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $found = is_array($row) ? $row : null;
        }

        return $found;
    }

    /** @param array<string, mixed> $data */
    public function upsertWorkspaceTicket(array $data, ?int $existingWsId = null): int
    {
        $wsTicketsTbl = AppTier::workspace()->moduleTable('tickets');
        if ($existingWsId !== null && $existingWsId > 0) {
            $this->pdo->prepare(
                "UPDATE `{$wsTicketsTbl}` SET `subject` = :subj, `description` = :descr, "
                . '`priority` = :prio, `category` = :cat WHERE `id` = :id AND `special_access` = 1'
            )->execute([
                ':subj' => $data['subject'], ':descr' => $data['description'],
                ':prio' => $data['priority'], ':cat' => $data['category'], ':id' => $existingWsId,
            ]);

            return $existingWsId;
        }

        return $this->insertFilteredRow($wsTicketsTbl, [
            'ticket_no' => $data['ticket_no'], 'subject' => $data['subject'],
            'ticket_type' => $data['ticket_type'], 'ticket_status' => $data['ticket_status'],
            'category' => $data['category'], 'priority' => $data['priority'],
            'company_id' => $data['company_id'], 'contract_id' => $data['contract_id'] ?? null,
            'sold_item_id' => $data['sold_item_id'] ?? null, 'channel' => 'portal',
            'first_response_due' => $data['first_response_due'] ?? null,
            'resolution_due' => $data['resolution_due'] ?? null, 'sla_status' => 'within_sla',
            'description' => $data['description'], 'is_sync_enabled' => 1, 'is_shared' => 1,
            'created_by' => $data['owner'], 'owner' => $data['owner'], 'special_access' => 1,
        ]);
    }

    public function attachWorkspaceRequesterContact(int $wsTicketId, ?int $wsContactId): void
    {
        $relTbl = AppTier::workspace()->relationTable('tickets_contacts_records');
        if ($wsTicketId <= 0 || $wsContactId === null || !$this->hasTable($relTbl)) {
            return;
        }
        $verb = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'INSERT OR IGNORE INTO'
            : 'INSERT IGNORE INTO';
        $this->pdo->prepare(
            "{$verb} `{$relTbl}` (`ticket_id`, `contact_id`, `role`) VALUES (:tid, :cid, 'requester')"
        )->execute([':tid' => $wsTicketId, ':cid' => $wsContactId]);
    }

    public function markCmsTicketSynced(int $cmsTicketId): void
    {
        $ticketsTbl = AppTier::cms()->moduleTable('tickets');
        $this->pdo->prepare("UPDATE `{$ticketsTbl}` SET `is_synced` = 1 WHERE `id` = :id")
            ->execute([':id' => $cmsTicketId]);
    }

    public function linkCmsReturnToWorkspaceTicket(int $returnId, string $ticketNo): void
    {
        $returnsTbl = AppTier::cms()->moduleTable('returns');
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $returnsTbl, 'ticket_no')) {
            $this->pdo->prepare("UPDATE `{$returnsTbl}` SET `ticket_no` = :tno WHERE `id` = :id")
                ->execute([':tno' => $ticketNo, ':id' => $returnId]);
        }
    }

    /** @param array<string, mixed> $data */
    public function insertWorkspaceCustomerCommentAndWakeTicket(array $data): int
    {
        $wsCommentsTbl = AppTier::workspace()->moduleTable('comments');
        $wsTicketsTbl = AppTier::workspace()->moduleTable('tickets');
        $wsTicketId = (int) $data['workspace_ticket_id'];
        $wsCommentId = $this->insertFilteredRow($wsCommentsTbl, [
            'content' => (string) $data['content'], 'target_module' => 'tickets',
            'target_record_id' => $wsTicketId, 'ticket_id' => $wsTicketId,
            'subprocess_ref' => 'tickets:' . $wsTicketId, 'company_id' => $data['company_id'] ?? null,
            'contact_id' => $data['contact_id'] ?? null,
            'author_display_name' => (string) ($data['author_display_name'] ?? 'Customer'),
            'author_origin_type' => 'cms_customer', 'is_sync_enabled' => 1,
            'owner' => (int) ($data['owner'] ?? 1), 'created_by' => (int) ($data['owner'] ?? 1),
            'special_access' => 1,
        ]);

        $slaWakeSql = SqlTableSchemaHelper::hasColumn($this->pdo, $wsTicketsTbl, 'sla_is_paused')
            ? ', `sla_is_paused` = 0, `sla_paused_at` = NULL, '
              . "`sla_status` = CASE WHEN `sla_status` = 'paused' THEN 'within_sla' ELSE `sla_status` END"
            : '';
        $this->pdo->prepare(
            "UPDATE `{$wsTicketsTbl}` "
            . "SET `ticket_status` = CASE WHEN `ticket_status` IN ('awaiting_response', 'pending', "
            . "'pending_reminder', 'pending_auto_close_success', 'pending_auto_close_unsuccessful', 'closed') "
            . "THEN 'in_progress' ELSE `ticket_status` END{$slaWakeSql} WHERE `id` = :tid"
        )->execute([':tid' => $wsTicketId]);

        return $wsCommentId;
    }

    public function markCmsCommentSynced(int $cmsCommentId): void
    {
        $commentsTbl = AppTier::cms()->moduleTable('ticket_comments');
        $this->pdo->prepare("UPDATE `{$commentsTbl}` SET `is_synced` = 1 WHERE `id` = :id")
            ->execute([':id' => $cmsCommentId]);
    }

    /**
     * @return array{tickets: list<int>, comments: list<int>, returns: list<int>, complaints: list<int>}
     */
    public function fetchUnsyncedIdsBatch(int $limit = 50): array
    {
        $lim = max(1, min(200, $limit));

        return [
            'tickets'    => $this->fetchUnsyncedFlagIds(AppTier::cms()->moduleTable('tickets'), $lim),
            'comments'   => $this->fetchUnsyncedFlagIds(AppTier::cms()->moduleTable('ticket_comments'), $lim),
            'returns'    => $this->fetchUnsyncedTicketNoIds(AppTier::cms()->moduleTable('returns'), $lim),
            'complaints' => $this->fetchUnsyncedTicketNoIds(AppTier::cms()->moduleTable('complaints'), $lim),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function insertFilteredRow(string $table, array $payload): int
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $filtered = array_intersect_key($payload, $cols);
        $colNames = '`' . implode('`, `', array_keys($filtered)) . '`';
        $placeholders = ':' . implode(', :', array_keys($filtered));
        $params = [];
        foreach ($filtered as $k => $v) {
            $params[':' . $k] = $v;
        }
        $this->pdo->prepare("INSERT INTO `{$table}` ({$colNames}) VALUES ({$placeholders})")->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<int> */
    private function fetchUnsyncedFlagIds(string $table, int $limit): array
    {
        if (!$this->hasTable($table)) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$table}` WHERE `is_synced` = 0 " . self::ACTIVE_ACCESS_SQL
            . 'ORDER BY `id` ASC LIMIT :lim'
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return list<int> */
    private function fetchUnsyncedTicketNoIds(string $table, int $limit): array
    {
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'ticket_no')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$table}` WHERE (`ticket_no` IS NULL OR `ticket_no` = '') "
            . self::ACTIVE_ACCESS_SQL . 'ORDER BY `id` ASC LIMIT :lim'
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}
