<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bMembershipRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\ShopDocumentNumberAllocator;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerTicketsRepositoryInterface;
use PDO;

/**
 * Tier 4 (`s_*`) SQL repository for unified customer tickets, returns, RMA claims, and comments.
 *
 * @package App\Modules\Shop\Customer\Infrastructure\Repository
 */
final readonly class SqlShopCustomerTicketsRepository implements ShopCustomerTicketsRepositoryInterface
{
    private const string TICKET_COLUMNS = 't.`id`, t.`ticket_no`, t.`crm_ticket_id`, t.`customer_id`, '
        . 't.`company_id`, t.`crm_company_id`, t.`requester_name`, t.`requester_email`, t.`requester_phone`, '
        . 't.`subject`, t.`description`, t.`category`, t.`ticket_type`, t.`ticket_status`, t.`priority`, '
        . 't.`channel`, t.`order_id`, t.`crm_order_id`, t.`order_number`, t.`contract_id`, t.`crm_contract_id`, '
        . 't.`sold_item_id`, t.`crm_sold_item_id`, t.`preferred_resolution`, t.`refund_iban`, t.`items_json`, '
        . 't.`sla_status`, t.`first_response_due`, t.`resolution_due`, t.`resolved_at`, t.`resolution_code`, '
        . 't.`resolution_comment`, t.`is_synced`, t.`created_at`, t.`updated_at`';

    private SqlShopB2bMembershipRepository $b2bMembership;

    public function __construct(
        private PDO $pdo,
        ?SqlShopB2bMembershipRepository $b2bMembership = null
    ) {
        $this->b2bMembership = $b2bMembership ?? new SqlShopB2bMembershipRepository($pdo);
    }

    public function listCustomerTickets(array $scope, int $limit = 50, int $offset = 0): array
    {
        if (!$this->hasTable('s_mod_tickets_records')) {
            return [];
        }
        [$whereSql, $params] = $this->buildOwnershipClause($scope);
        $cat = trim((string) ($scope['category'] ?? ''));
        if ($cat !== '' && $cat !== 'all') {
            $whereSql .= ' AND t.`category` = :cat';
            $params[':cat'] = $cat;
        }
        $st = trim((string) ($scope['status'] ?? ''));
        if ($st === 'open') {
            $whereSql .= " AND t.`ticket_status` NOT IN ('closed', 'rejected')";
        } elseif ($st !== '' && $st !== 'all') {
            $whereSql .= ' AND t.`ticket_status` = :st';
            $params[':st'] = $st;
        }

        $sql = 'SELECT ' . self::TICKET_COLUMNS
            . ' FROM `s_mod_tickets_records` t WHERE ' . $whereSql
            . ' ORDER BY t.`updated_at` DESC, t.`id` DESC LIMIT :lim OFFSET :off';
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->bindValue(':off', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function summarizeCustomerTickets(array $scope): array
    {
        if (!$this->hasTable('s_mod_tickets_records')) {
            return ['total' => 0, 'open' => 0, 'returns' => 0, 'complaints' => 0];
        }
        [$whereSql, $params] = $this->buildOwnershipClause($scope);
        $sql = 'SELECT COUNT(*) AS `total`, '
            . "SUM(CASE WHEN t.`ticket_status` NOT IN ('closed', 'rejected') THEN 1 ELSE 0 END) AS `open`, "
            . "SUM(CASE WHEN t.`category` = 'return' THEN 1 ELSE 0 END) AS `returns`, "
            . "SUM(CASE WHEN t.`category` = 'complaint' THEN 1 ELSE 0 END) AS `complaints` "
            . 'FROM `s_mod_tickets_records` t WHERE ' . $whereSql;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total'      => (int) ($row['total'] ?? 0),
            'open'       => (int) ($row['open'] ?? 0),
            'returns'    => (int) ($row['returns'] ?? 0),
            'complaints' => (int) ($row['complaints'] ?? 0),
        ];
    }

    public function findCustomerTicketById(array $scope, int $ticketId): ?array
    {
        if ($ticketId <= 0 || !$this->hasTable('s_mod_tickets_records')) {
            return null;
        }
        [$whereSql, $params] = $this->buildOwnershipClause($scope);
        $params[':tid'] = $ticketId;
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::TICKET_COLUMNS
            . ' FROM `s_mod_tickets_records` t WHERE t.`id` = :tid AND ' . $whereSql . ' LIMIT 1'
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findTicketComments(int $ticketId): array
    {
        if ($ticketId <= 0 || !$this->hasTable('s_mod_ticket_comments_records')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `ticket_id`, `crm_comment_id`, `content`, `author_display_name`, '
            . '`author_origin_type`, `attachments_json`, `is_synced`, `created_at` '
            . 'FROM `s_mod_ticket_comments_records` '
            . 'WHERE `ticket_id` = :tid AND COALESCE(`special_access`, 1) = 1 '
            . 'ORDER BY `created_at` ASC, `id` ASC LIMIT 200'
        );
        $stmt->execute([':tid' => $ticketId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createTicket(array $payload): array
    {
        $category = (string) ($payload['category'] ?? 'other');
        $entityKey = match ($category) {
            'return'    => 'returns',
            'complaint' => 'complaints',
            default     => 'tickets',
        };
        $ticketNo = trim((string) ($payload['ticket_no'] ?? ''));
        if ($ticketNo === '') {
            $ticketNo = ShopDocumentNumberAllocator::allocateDocumentNumber($this->pdo, $entityKey);
        }
        $ticketType = match ($category) {
            'complaint' => 'incident',
            'billing', 'order_support' => 'consultation',
            default => 'service_request',
        };
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO `s_mod_tickets_records` ('
            . '`ticket_no`, `customer_id`, `company_id`, `crm_company_id`, `requester_name`, `requester_email`, '
            . '`requester_phone`, `subject`, `description`, `category`, `ticket_type`, `ticket_status`, '
            . '`priority`, `channel`, `order_id`, `crm_order_id`, `order_number`, `contract_id`, `crm_contract_id`, '
            . '`sold_item_id`, `crm_sold_item_id`, `preferred_resolution`, `refund_iban`, `items_json`, '
            . '`is_shared`, `is_synced`, `special_access`, `created_at`, `updated_at`'
            . ') VALUES ('
            . ':tno, :cid, :scmp, :ccmp, :rname, :remail, :rphone, :subj, :descr, :cat, :ttype, :tstat, '
            . ':prio, :chan, :oid, :coid, :ono, :ctid, :cctid, :siid, :csiid, :pres, :iban, :items, '
            . '1, 0, 1, :now, :now2)'
        );
        $stmt->execute([
            ':tno' => $ticketNo, ':cid' => $payload['customer_id'] ?? null,
            ':scmp' => $payload['company_id'] ?? null, ':ccmp' => $payload['crm_company_id'] ?? null,
            ':rname' => (string) ($payload['requester_name'] ?? 'Customer'),
            ':remail' => (string) ($payload['requester_email'] ?? ''),
            ':rphone' => $payload['requester_phone'] ?? null, ':subj' => (string) $payload['subject'],
            ':descr' => (string) ($payload['description'] ?? ''), ':cat' => $category,
            ':ttype' => (string) ($payload['ticket_type'] ?? $ticketType), ':tstat' => 'verification',
            ':prio' => (string) ($payload['priority'] ?? 'p3_medium'), ':chan' => 'portal',
            ':oid' => $payload['order_id'] ?? null, ':coid' => $payload['crm_order_id'] ?? null,
            ':ono' => $payload['order_number'] ?? null, ':ctid' => $payload['contract_id'] ?? null,
            ':cctid' => $payload['crm_contract_id'] ?? null, ':siid' => $payload['sold_item_id'] ?? null,
            ':csiid' => $payload['crm_sold_item_id'] ?? null, ':pres' => $payload['preferred_resolution'] ?? null,
            ':iban' => $payload['refund_iban'] ?? null, ':items' => $payload['items_json'] ?? null,
            ':now' => $now, ':now2' => $now,
        ]);

        return ['id' => (int) $this->pdo->lastInsertId(), 'ticket_no' => $ticketNo];
    }

    public function addCustomerComment(int $ticketId, array $payload): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO `s_mod_ticket_comments_records` ('
            . '`ticket_id`, `content`, `author_display_name`, `author_origin_type`, '
            . '`attachments_json`, `is_synced`, `special_access`, `created_at`, `updated_at`'
            . ') VALUES (:tid, :cnt, :auth, :orig, :att, 0, 1, :now, :now2)'
        );
        $stmt->execute([
            ':tid' => $ticketId, ':cnt' => (string) $payload['content'],
            ':auth' => (string) ($payload['author_display_name'] ?? 'Customer'),
            ':orig' => 'shop_customer', ':att' => $payload['attachments_json'] ?? null,
            ':now' => $now, ':now2' => $now,
        ]);
        $commentId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'UPDATE `s_mod_tickets_records` '
            . "SET `ticket_status` = CASE WHEN `ticket_status` IN ('awaiting_response', 'pending', "
            . "'pending_reminder', 'pending_auto_close_success', 'pending_auto_close_unsuccessful', 'closed') "
            . "THEN 'in_progress' ELSE `ticket_status` END, `updated_at` = :now WHERE `id` = :tid"
        )->execute([':now' => $now, ':tid' => $ticketId]);

        return $commentId;
    }

    public function resolveVerifiedCompanyPair(int $customerId): array
    {
        return $this->b2bMembership->fetchVerifiedCustomerCompanyPair($customerId);
    }

    public function findOwnedOrderSummary(int $customerId, ?int $shopCompanyId, int $orderId): ?array
    {
        if ($orderId <= 0 || !$this->hasTable('s_mod_orders_records')) {
            return null;
        }
        $where = $shopCompanyId !== null ? '(`user_id` = :uid OR `company_id` = :scid)' : '`user_id` = :uid';
        $params = [':oid' => $orderId, ':uid' => $customerId]
            + ($shopCompanyId !== null ? [':scid' => $shopCompanyId] : []);
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_order_id`, `order_number` FROM `s_mod_orders_records` '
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

    public function findOwnedContractSummary(?int $shopCompanyId, ?int $crmCompanyId, int $contractId): ?array
    {
        if (
            $contractId <= 0
            || ($shopCompanyId === null && $crmCompanyId === null)
            || !$this->hasTable('s_mod_contracts_records')
        ) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_contract_id`, `contract_no` FROM `s_mod_contracts_records` '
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

    public function findOwnedSoldItemSummary(
        int $customerId,
        ?int $shopCompanyId,
        ?int $crmCompanyId,
        int $soldItemId
    ): ?array {
        if ($soldItemId <= 0 || !$this->hasTable('s_mod_sold_items_records')) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT s.`id`, s.`crm_sold_item_id`, s.`sold_item_name` FROM `s_mod_sold_items_records` s '
            . 'LEFT JOIN `s_mod_orders_records` o ON o.`id` = s.`order_id` '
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
        if (!$this->hasTable('s_mod_orders_records')) {
            return [];
        }
        $where = $shopCompanyId !== null ? '(`user_id` = :uid OR `company_id` = :scid)' : '`user_id` = :uid';
        $params = [':uid' => $customerId];
        if ($shopCompanyId !== null) {
            $params[':scid'] = $shopCompanyId;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `order_number`, `status`, `total_gross`, `currency`, `created_at` '
            . "FROM `s_mod_orders_records` WHERE {$where} AND COALESCE(`special_access`, 1) = 1 "
            . 'ORDER BY `id` DESC LIMIT 40'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function fetchOwnedContractsList(?int $shopCompanyId, ?int $crmCompanyId): array
    {
        if (($shopCompanyId === null && $crmCompanyId === null) || !$this->hasTable('s_mod_contracts_records')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `contract_no`, `contract_name`, `sla_level` FROM `s_mod_contracts_records` '
            . 'WHERE COALESCE(`special_access`, 1) = 1 AND (`company_id` = :scid OR `crm_company_id` = :ccid) '
            . 'ORDER BY `id` DESC LIMIT 30'
        );
        $stmt->execute([':scid' => $shopCompanyId ?? -1, ':ccid' => $crmCompanyId ?? -1]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function fetchOwnedSoldItemsList(int $customerId, ?int $shopCompanyId, ?int $crmCompanyId): array
    {
        if (!$this->hasTable('s_mod_sold_items_records')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT s.`id`, s.`sold_item_no`, s.`sold_item_name`, s.`identifier` '
            . 'FROM `s_mod_sold_items_records` s '
            . 'LEFT JOIN `s_mod_orders_records` o ON o.`id` = s.`order_id` '
            . 'WHERE COALESCE(s.`special_access`, 1) = 1 '
            . 'AND (o.`user_id` = :uid OR s.`company_id` = :scid OR s.`crm_company_id` = :ccid) '
            . 'ORDER BY s.`id` DESC LIMIT 40'
        );
        $stmt->execute([':uid' => $customerId, ':scid' => $shopCompanyId ?? -1, ':ccid' => $crmCompanyId ?? -1]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array{customer_id: int, email: string, shop_company_id: ?int, crm_company_id: ?int} $scope
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildOwnershipClause(array $scope): array
    {
        $clauses = ['t.`customer_id` = :cid'];
        $params = [':cid' => $scope['customer_id']];
        $email = strtolower(trim($scope['email']));
        if ($email !== '') {
            $clauses[] = 'LOWER(t.`requester_email`) = :remail';
            $params[':remail'] = $email;
        }
        if ($scope['shop_company_id'] !== null) {
            $clauses[] = 't.`company_id` = :scid';
            $params[':scid'] = $scope['shop_company_id'];
        }
        if ($scope['crm_company_id'] !== null) {
            $clauses[] = 't.`crm_company_id` = :ccid';
            $params[':ccid'] = $scope['crm_company_id'];
        }
        $whereSql = 'COALESCE(t.`special_access`, 1) = 1 AND COALESCE(t.`is_shared`, 1) = 1 '
            . 'AND (' . implode(' OR ', $clauses) . ')';

        return [$whereSql, $params];
    }

    private function hasTable(string $tableName): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) !== [];
    }
}
