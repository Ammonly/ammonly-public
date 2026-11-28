<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\ShopComplaintTicketSyncService;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Modules\Shop\Customer\Domain\Exception\ShopAftersalesException;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Service managing customer warranty and statutory defect complaints (RMA),
 * bridged directly with CRM/Helpdesk Tickets (#50 / #2050).
 *
 * @package App\Modules\Shop\Customer\Application\Service
 */
final readonly class ShopComplaintService
{
    public const array ALLOWED_SOLUTIONS = ['repair', 'replacement', 'price_reduction', 'refund'];
    private const string DEFAULT_CUSTOMER_EMAIL = 'customer@storefront.local';

    private ShopComplaintTicketSyncService $ticketSync;

    public function __construct(
        private PDO $pdo,
        ?ShopComplaintTicketSyncService $ticketSync = null,
        ?ShopSyncOutboxService $outboxService = null
    ) {
        $this->ticketSync = $ticketSync ?? new ShopComplaintTicketSyncService($pdo, null, null, $outboxService);
    }

    /**
     * Files a new product defect complaint (RMA) with anti-IDOR verification and syncs to Tickets (#50/#2050).
     *
     * @param list<array{order_item_id: int, quantity: int, serial_number?: string|null}> $items
     * @return array{id: int, rma_number: string, complaint_number: string, crm_ticket_id: ?int}
     */
    public function createComplaint(
        int $orderId, int $customerId, array $items, string $defectDescription, string $preferredSolution = 'repair'
    ): array {
        $cleanDesc = trim($defectDescription);
        if ($cleanDesc === '' || mb_strlen($cleanDesc) < 10) {
            throw new InvalidArgumentException('Defect description must be at least 10 characters long.');
        }
        $solution = in_array($preferredSolution, self::ALLOWED_SOLUTIONS, true) ? $preferredSolution : 'repair';
        if ($items === []) {
            throw new InvalidArgumentException('Please select the product for complaint.');
        }

        $orderRow = $this->findCustomerOrder($orderId, $customerId);
        if ($orderRow === null) {
            throw new ShopAftersalesException('Order not found or insufficient permissions to file a complaint.');
        }
        $ordStatus = strtolower(trim((string) ($orderRow['status'] ?? '')));
        $payStatus = strtolower(trim((string) ($orderRow['payment_status'] ?? '')));
        if ($ordStatus === 'cancelled' || ($payStatus !== '' && $payStatus !== 'paid')) {
            throw new ShopAftersalesException('Only paid, non-cancelled orders are eligible for RMA complaints.');
        }

        $contact = $this->resolveCustomerContact($customerId);
        $rmaNumber = $this->generateRmaNumber();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $complaintId = $this->insertComplaintHeader(
                $rmaNumber, $orderId, $customerId, $cleanDesc, $solution, $contact, $now
            );
            $persistedItems = $this->insertComplaintItems($complaintId, $orderId, $items);
            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $crmTicketId = $this->ticketSync->syncComplaintToTickets([
            'complaint_id' => $complaintId, 'rma_number' => $rmaNumber, 'order_id' => $orderId,
            'order_number' => (string) ($orderRow['order_number'] ?? ('#' . $orderId)),
            'customer_id' => $customerId, 'contact_person' => $contact['person'],
            'contact_email' => $contact['email'], 'contact_phone' => $contact['phone'],
            'preferred_solution' => $solution, 'defect_description' => $cleanDesc, 'items' => $persistedItems,
        ]);
        if ($contact['email'] !== '') {
            (new \App\Modules\Shop\Application\Service\ShopTransactionalMailerService($this->pdo))->sendTemplate(
                'SHOP_RMA_SUBMITTED',
                $contact['email'],
                $contact['person'],
                ['complaint_number' => $rmaNumber, 'ticket_no' => (string) ($crmTicketId ?? $complaintId)]
            );
        }

        return [
            'id' => $complaintId, 'rma_number' => $rmaNumber,
            'complaint_number' => $rmaNumber, 'crm_ticket_id' => $crmTicketId,
        ];
    }

    /**
     * Lists all complaints filed by a specific customer, enriched with live Ticket status.
     *
     * @return list<array<string, mixed>>
     */
    public function getCustomerComplaints(int $customerId): array
    {
        $select = $this->buildComplaintSelectColumns('c');
        $stmt = $this->pdo->prepare(
            "SELECT {$select}, o.`order_number` "
            . 'FROM `s_mod_complaints_records` c '
            . 'JOIN `s_mod_orders_records` o ON o.`id` = c.`order_id` '
            . 'WHERE c.`customer_id` = :cid '
            . 'ORDER BY c.`id` DESC'
        );
        $stmt->execute([':cid' => $customerId]);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = $this->normalizeComplaintRow($row);
        }

        return $this->ticketSync->enrichComplaintRowsBatch($rows);
    }

    /**
     * Resolves complaint details with items and live Ticket status (anti-IDOR guarded).
     *
     * @return array<string, mixed>|null
     */
    public function getComplaintDetails(int $complaintId, int $customerId): ?array
    {
        $select = $this->buildComplaintSelectColumns('c');
        $stmt = $this->pdo->prepare(
            "SELECT {$select}, o.`order_number`, o.`created_at` AS `order_date` "
            . 'FROM `s_mod_complaints_records` c '
            . 'JOIN `s_mod_orders_records` o ON o.`id` = c.`order_id` '
            . 'WHERE c.`id` = :cid AND c.`customer_id` = :cust_id LIMIT 1'
        );
        $stmt->execute([':cid' => $complaintId, ':cust_id' => $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $normalized = $this->ticketSync->enrichComplaintRowFromTickets($this->normalizeComplaintRow($row));
        $normalized['items'] = $this->fetchComplaintItems($complaintId);

        return $normalized;
    }

    /** @return array<string, mixed>|null */
    private function findCustomerOrder(int $orderId, int $customerId): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records');
        $ownerCol = isset($cols['user_id']) ? 'user_id' : 'customer_id';
        $select = isset($cols['order_number']) ? '`id`, `order_number`' : '`id`';
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM `s_mod_orders_records` WHERE `id` = :oid AND `{$ownerCol}` = :cid LIMIT 1"
        );
        $stmt->execute([':oid' => $orderId, ':cid' => $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array{person: string, email: string, phone: ?string} $contact */
    private function insertComplaintHeader(
        string $rmaNumber, int $orderId, int $customerId, string $cleanDesc,
        string $solution, array $contact, string $now
    ): int {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_complaints_records');
        if (isset($cols['complaint_number'])) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `s_mod_complaints_records` '
                . '(`complaint_number`, `order_id`, `customer_id`, `status`, `resolution_type`, '
                . '`defect_description`, `contact_person`, `contact_email`, `contact_phone`, '
                . '`created_at`, `updated_at`) '
                . "VALUES (:rma, :oid, :cid, 'new', :sol, :descr, :person, :email, :phone, :now, :now)"
            );
            $stmt->execute([
                ':rma' => $rmaNumber, ':oid' => $orderId, ':cid' => $customerId, ':sol' => $solution,
                ':descr' => $cleanDesc, ':person' => $contact['person'], ':email' => $contact['email'],
                ':phone' => $contact['phone'], ':now' => $now,
            ]);
            return (int) $this->pdo->lastInsertId();
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO `s_mod_complaints_records` '
            . '(`rma_number`, `order_id`, `customer_id`, `status`, `defect_description`, '
            . '`preferred_solution`, `created_at`, `updated_at`) '
            . "VALUES (:rma, :oid, :cid, 'new', :descr, :sol, :now, :now)"
        );
        $stmt->execute([
            ':rma' => $rmaNumber, ':oid' => $orderId, ':cid' => $customerId,
            ':descr' => $cleanDesc, ':sol' => $solution, ':now' => $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return array{person: string, email: string, phone: ?string} */
    private function resolveCustomerContact(int $customerId): array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_users_records') === []) {
            return ['person' => 'Customer', 'email' => self::DEFAULT_CUSTOMER_EMAIL, 'phone' => null];
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `first_name`, `last_name`, `email`, `phone` '
                . 'FROM `s_mod_users_records` WHERE `id` = :id LIMIT 1'
            );
            $stmt->execute([':id' => $customerId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $person = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
                return [
                    'person' => $person !== '' ? $person : (string) ($row['email'] ?? 'Customer'),
                    'email'  => (string) ($row['email'] ?? self::DEFAULT_CUSTOMER_EMAIL),
                    'phone'  => !empty($row['phone']) ? (string) $row['phone'] : null,
                ];
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return ['person' => 'Customer', 'email' => self::DEFAULT_CUSTOMER_EMAIL, 'phone' => null];
    }

    /**
     * @param list<array{order_item_id: int, quantity: int, serial_number?: string|null}> $items
     * @return list<array<string, mixed>>
     */
    private function insertComplaintItems(int $complaintId, int $orderId, array $items): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_complaint_items_records');
        $hasModernCols = isset($cols['product_name']);
        $persisted = [];

        foreach ($items as $item) {
            $oiId = (int) $item['order_item_id'];
            $orderItem = $this->findOrderItem($oiId, $orderId);
            if ($orderItem === null) {
                throw new InvalidArgumentException('Selected complaint item does not belong to this order.');
            }
            $qty = min(max(1, (int) $item['quantity']), max(1, (int) ($orderItem['quantity'] ?? 1)));
            $serial = isset($item['serial_number']) && trim((string) $item['serial_number']) !== ''
                ? mb_substr(trim((string) $item['serial_number']), 0, 128)
                : null;
            $this->persistSingleComplaintItem($complaintId, $oiId, $orderItem, $qty, $serial, $hasModernCols);
            $persisted[] = [
                'order_item_id' => $oiId,
                'product_name'  => (string) ($orderItem['product_name'] ?? ''),
                'sku'           => (string) ($orderItem['sku'] ?? ''),
                'quantity'      => $qty,
                'serial_number' => $serial,
            ];
        }

        if ($persisted === []) {
            throw new InvalidArgumentException('Please select the product for complaint.');
        }

        return $persisted;
    }

    /** @param array<string, mixed> $orderItem */
    private function persistSingleComplaintItem(
        int $complaintId,
        int $oiId,
        array $orderItem,
        int $qty,
        ?string $serial,
        bool $hasModernCols
    ): void {
        if ($hasModernCols) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO `s_mod_complaint_items_records` '
                . '(`complaint_id`, `order_item_id`, `product_id`, `product_name`, `sku`, `quantity`, `serial_number`) '
                . 'VALUES (:cid, :oiid, :pid, :pname, :sku, :qty, :serial)'
            );
            $stmt->execute([
                ':cid' => $complaintId, ':oiid' => $oiId,
                ':pid' => !empty($orderItem['product_id']) ? (int) $orderItem['product_id'] : null,
                ':pname' => (string) ($orderItem['product_name'] ?? ''),
                ':sku' => (string) ($orderItem['sku'] ?? ''), ':qty' => $qty, ':serial' => $serial,
            ]);
            return;
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO `s_mod_complaint_items_records` '
            . '(`complaint_id`, `order_item_id`, `quantity`, `serial_number`) VALUES (:cid, :oiid, :qty, :serial)'
        );
        $stmt->execute([':cid' => $complaintId, ':oiid' => $oiId, ':qty' => $qty, ':serial' => $serial]);
    }

    /** @return array<string, mixed>|null */
    private function findOrderItem(int $orderItemId, int $orderId): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_order_items_records');
        $nameCol = isset($cols['name']) ? 'name' : 'item_name';
        $prodCol = isset($cols['product_id']) ? '`product_id`, ' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `order_id`, {$prodCol}`{$nameCol}` AS `product_name`, `sku`, `quantity` "
            . 'FROM `s_mod_order_items_records` WHERE `id` = :item_id LIMIT 1'
        );
        $stmt->execute([':item_id' => $orderItemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && (int) $row['order_id'] === $orderId ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    private function fetchComplaintItems(int $complaintId): array
    {
        $ciCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_complaint_items_records');
        $oiCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_order_items_records');
        $oiNameCol = isset($oiCols['name']) ? 'name' : 'item_name';
        $selectCi = isset($ciCols['product_name'])
            ? 'ci.`id`, ci.`complaint_id`, ci.`order_item_id`, ci.`product_id`, ci.`product_name`, '
                . 'ci.`sku`, ci.`quantity`, ci.`serial_number`'
            : 'ci.`id`, ci.`complaint_id`, ci.`order_item_id`, ci.`quantity`, ci.`serial_number`';

        $stmt = $this->pdo->prepare(
            "SELECT {$selectCi}, oi.`{$oiNameCol}` AS `item_name`, oi.`sku` AS `order_sku` "
            . 'FROM `s_mod_complaint_items_records` ci '
            . 'LEFT JOIN `s_mod_order_items_records` oi ON oi.`id` = ci.`order_item_id` '
            . 'WHERE ci.`complaint_id` = :cid'
        );
        $stmt->execute([':cid' => $complaintId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($items as &$item) {
            $resolvedName = (string) ($item['product_name'] ?? $item['item_name'] ?? '');
            $item['item_name'] = $resolvedName;
            $item['product_name'] = $resolvedName;
            $item['sku'] = (string) ($item['sku'] ?? $item['order_sku'] ?? '');
        }

        /** @var list<array<string, mixed>> $items */
        return $items;
    }

    private function buildComplaintSelectColumns(string $alias): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_complaints_records');
        $wanted = [
            'id', 'complaint_number', 'rma_number', 'order_id', 'customer_id', 'crm_ticket_id',
            'helpdesk_ticket_id', 'ticket_no', 'status', 'resolution_type', 'preferred_solution',
            'defect_description', 'internal_notes', 'admin_notes', 'resolved_at', 'created_at', 'updated_at',
        ];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($cols[$c])));

        return implode(', ', array_map(static fn(string $c): string => "{$alias}.`{$c}`", $present));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeComplaintRow(array $row): array
    {
        $number = (string) ($row['complaint_number'] ?? $row['rma_number'] ?? '');
        $solution = (string) ($row['resolution_type'] ?? $row['preferred_solution'] ?? 'repair');
        $row['complaint_number'] = $number;
        $row['rma_number'] = $number;
        $row['resolution_type'] = $solution;
        $row['preferred_solution'] = $solution;
        $row['admin_notes'] = $row['admin_notes'] ?? $row['internal_notes'] ?? null;

        return $row;
    }

    private function generateRmaNumber(): string
    {
        $pfx = \App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository
            ::resolveDocumentPrefix($this->pdo, 'complaints');

        return sprintf('%s-%s-%s', $pfx, (new DateTimeImmutable())->format('Ym'), strtoupper(bin2hex(random_bytes(2))));
    }
}
