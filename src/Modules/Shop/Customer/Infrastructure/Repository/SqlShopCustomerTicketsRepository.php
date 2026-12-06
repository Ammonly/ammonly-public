<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bMembershipRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\ShopDocumentNumberAllocator;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerTicketsRepositoryInterface;
use PDO;

/**
 * Tier-scoped SQL repository for unified customer tickets, returns, RMA claims, and comments.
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
    private SqlShopTicketOwnedRelationRepository $relationLookup;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?SqlShopB2bMembershipRepository $b2bMembership = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
        $this->b2bMembership = $b2bMembership ?? new SqlShopB2bMembershipRepository($pdo, $this->tablePrefix);
        $this->relationLookup = new SqlShopTicketOwnedRelationRepository($pdo, $this->tablePrefix);
    }

    public function listCustomerTickets(array $scope, int $limit = 50, int $offset = 0): array
    {
        $ticketsTable = $this->ticketsTable();
        if (!$this->hasTable($ticketsTable)) {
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
            . " FROM `{$ticketsTable}` t WHERE " . $whereSql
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
        $ticketsTable = $this->ticketsTable();
        if (!$this->hasTable($ticketsTable)) {
            return ['total' => 0, 'open' => 0, 'returns' => 0, 'complaints' => 0];
        }
        [$whereSql, $params] = $this->buildOwnershipClause($scope);
        $sql = 'SELECT COUNT(*) AS `total`, '
            . "SUM(CASE WHEN t.`ticket_status` NOT IN ('closed', 'rejected') THEN 1 ELSE 0 END) AS `open`, "
            . "SUM(CASE WHEN t.`category` = 'return' THEN 1 ELSE 0 END) AS `returns`, "
            . "SUM(CASE WHEN t.`category` = 'complaint' THEN 1 ELSE 0 END) AS `complaints` "
            . "FROM `{$ticketsTable}` t WHERE " . $whereSql;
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
        $ticketsTable = $this->ticketsTable();
        if ($ticketId <= 0 || !$this->hasTable($ticketsTable)) {
            return null;
        }
        [$whereSql, $params] = $this->buildOwnershipClause($scope);
        $params[':tid'] = $ticketId;
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::TICKET_COLUMNS
            . " FROM `{$ticketsTable}` t WHERE t.`id` = :tid AND " . $whereSql . ' LIMIT 1'
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findTicketComments(int $ticketId): array
    {
        $commentsTable = $this->ticketCommentsTable();
        if ($ticketId <= 0 || !$this->hasTable($commentsTable)) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `ticket_id`, `crm_comment_id`, `content`, `author_display_name`, '
            . '`author_origin_type`, `attachments_json`, `is_synced`, `created_at` '
            . "FROM `{$commentsTable}` "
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
            'INSERT INTO `' . $this->ticketsTable() . '` ('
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
            'INSERT INTO `' . $this->ticketCommentsTable() . '` ('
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
            'UPDATE `' . $this->ticketsTable() . '` '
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
        return $this->relationLookup->findOwnedOrderSummary($customerId, $shopCompanyId, $orderId);
    }

    public function findOwnedContractSummary(?int $shopCompanyId, ?int $crmCompanyId, int $contractId): ?array
    {
        return $this->relationLookup->findOwnedContractSummary($shopCompanyId, $crmCompanyId, $contractId);
    }

    public function findOwnedSoldItemSummary(
        int $customerId,
        ?int $shopCompanyId,
        ?int $crmCompanyId,
        int $soldItemId
    ): ?array {
        return $this->relationLookup->findOwnedSoldItemSummary($customerId, $shopCompanyId, $crmCompanyId, $soldItemId);
    }

    public function loadCreationFormRelationOptions(
        int $customerId,
        ?int $shopCompanyId,
        ?int $crmCompanyId
    ): array {
        return $this->relationLookup->loadCreationFormRelationOptions($customerId, $shopCompanyId, $crmCompanyId);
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

    private function ticketsTable(): string
    {
        return $this->tablePrefix . 'mod_tickets_records';
    }

    private function ticketCommentsTable(): string
    {
        return $this->tablePrefix . 'mod_ticket_comments_records';
    }
}
