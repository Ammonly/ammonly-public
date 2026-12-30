<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Core\Security\Identity\ActorEmailVerificationInspector;

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\ActiveTierContext;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * PDO persistence repository for storefront RMA defect complaints (`<prefix>mod_complaints_records`
 * and `<prefix>mod_complaint_items_records`), enforcing customer order ownership and verified email checks.
 */
final readonly class SqlTierComplaintRepository
{
    private const string DEFAULT_CUSTOMER_EMAIL = 'customer@cms.local';
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
    }

    /** @return array<string, mixed>|null */
    public function findCustomerOrder(int $orderId, int $customerId): ?array
    {
        $usersTable = $this->tablePrefix . 'mod_users_records';
        $verTable = ActorEmailVerificationInspector::tableName($this->tablePrefix);
        $hasIdentitySchema = SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable) !== []
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $verTable) !== [];
        if ($hasIdentitySchema && !ActorEmailVerificationInspector::isCustomerEmailVerified(
            $this->pdo,
            $customerId,
            $this->tablePrefix
        )) {
            return null;
        }
        $ordersTable = $this->ordersTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $ownerCol = isset($cols['user_id']) ? 'user_id' : 'customer_id';
        $wanted = ['id', 'order_number', 'status', 'payment_status'];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($cols[$c])));
        $select = $present !== [] ? '`' . implode('`, `', $present) . '`' : '`id`';
        $stmt = $this->pdo->prepare(
            "SELECT {$select} FROM `{$ordersTable}` WHERE `id` = :oid AND `{$ownerCol}` = :cid LIMIT 1"
        );
        $stmt->execute([':oid' => $orderId, ':cid' => $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array{person: string, email: string, phone: ?string} */
    public function resolveCustomerContact(int $customerId): array
    {
        $usersTable = $this->tablePrefix . 'mod_users_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $usersTable) === []) {
            return ['person' => 'Customer', 'email' => self::DEFAULT_CUSTOMER_EMAIL, 'phone' => null];
        }
        try {
            $stmt = $this->pdo->prepare(
                "SELECT `first_name`, `last_name`, `email`, `phone` FROM `{$usersTable}` WHERE `id` = :id LIMIT 1"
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

    /** @param array{person: string, email: string, phone: ?string} $contact */
    public function insertComplaintHeader(
        string $rmaNumber,
        int $orderId,
        int $customerId,
        string $cleanDesc,
        string $solution,
        array $contact,
        string $now
    ): int {
        $complaintsTable = $this->complaintsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $complaintsTable);
        if (isset($cols['complaint_number'])) {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$complaintsTable}` "
                . '(`complaint_number`, `order_id`, `customer_id`, `status`, `resolution_type`, '
                . '`defect_description`, `contact_person`, `contact_email`, `contact_phone`, '
                . '`created_at`, `updated_at`) '
                . "VALUES (:rma, :oid, :cid, 'new', :sol, :descr, :person, :email, :phone, :created, :updated)"
            );
            $stmt->execute([
                ':rma' => $rmaNumber, ':oid' => $orderId, ':cid' => $customerId, ':sol' => $solution,
                ':descr' => $cleanDesc, ':person' => $contact['person'], ':email' => $contact['email'],
                ':phone' => $contact['phone'], ':created' => $now, ':updated' => $now,
            ]);

            return (int) $this->pdo->lastInsertId();
        }

        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$complaintsTable}` "
            . '(`rma_number`, `order_id`, `customer_id`, `status`, `defect_description`, '
            . '`preferred_solution`, `created_at`, `updated_at`) '
            . "VALUES (:rma, :oid, :cid, 'new', :descr, :sol, :created, :updated)"
        );
        $stmt->execute([
            ':rma' => $rmaNumber, ':oid' => $orderId, ':cid' => $customerId,
            ':descr' => $cleanDesc, ':sol' => $solution, ':created' => $now, ':updated' => $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<array{order_item_id: int, quantity: int, serial_number?: string|null}> $items
     * @return list<array<string, mixed>>
     */
    public function insertComplaintItems(int $complaintId, int $orderId, array $items): array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->complaintItemsTable());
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

    /** @return list<array<string, mixed>> */
    public function fetchCustomerComplaintRows(int $customerId): array
    {
        $select = $this->buildComplaintSelectColumns('c');
        $stmt = $this->pdo->prepare(
            "SELECT {$select}, o.`order_number` "
            . 'FROM `' . $this->complaintsTable() . '` c '
            . 'JOIN `' . $this->ordersTable() . '` o ON o.`id` = c.`order_id` '
            . 'WHERE c.`customer_id` = :cid ORDER BY c.`id` DESC'
        );
        $stmt->execute([':cid' => $customerId]);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = $this->normalizeComplaintRow($row);
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function fetchCustomerComplaintHeader(int $complaintId, int $customerId): ?array
    {
        $select = $this->buildComplaintSelectColumns('c');
        $stmt = $this->pdo->prepare(
            "SELECT {$select}, o.`order_number`, o.`created_at` AS `order_date` "
            . 'FROM `' . $this->complaintsTable() . '` c '
            . 'JOIN `' . $this->ordersTable() . '` o ON o.`id` = c.`order_id` '
            . 'WHERE c.`id` = :cid AND c.`customer_id` = :cust_id LIMIT 1'
        );
        $stmt->execute([':cid' => $complaintId, ':cust_id' => $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->normalizeComplaintRow($row) : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchComplaintItems(int $complaintId): array
    {
        $complaintItemsTable = $this->complaintItemsTable();
        $orderItemsTable = $this->orderItemsTable();
        $ciCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $complaintItemsTable);
        $oiCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $orderItemsTable);
        $oiNameCol = isset($oiCols['name']) ? 'name' : 'item_name';
        $selectCi = isset($ciCols['product_name'])
            ? 'ci.`id`, ci.`complaint_id`, ci.`order_item_id`, ci.`product_id`, ci.`product_name`, '
                . 'ci.`sku`, ci.`quantity`, ci.`serial_number`'
            : 'ci.`id`, ci.`complaint_id`, ci.`order_item_id`, ci.`quantity`, ci.`serial_number`';

        $stmt = $this->pdo->prepare(
            "SELECT {$selectCi}, oi.`{$oiNameCol}` AS `item_name`, oi.`sku` AS `order_sku` "
            . "FROM `{$complaintItemsTable}` ci "
            . "LEFT JOIN `{$orderItemsTable}` oi ON oi.`id` = ci.`order_item_id` "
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

    /** @param array<string, mixed> $orderItem */
    private function persistSingleComplaintItem(
        int $complaintId,
        int $oiId,
        array $orderItem,
        int $qty,
        ?string $serial,
        bool $hasModernCols
    ): void {
        $itemsTable = $this->complaintItemsTable();
        if ($hasModernCols) {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$itemsTable}` "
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
            "INSERT INTO `{$itemsTable}` "
            . '(`complaint_id`, `order_item_id`, `quantity`, `serial_number`) VALUES (:cid, :oiid, :qty, :serial)'
        );
        $stmt->execute([':cid' => $complaintId, ':oiid' => $oiId, ':qty' => $qty, ':serial' => $serial]);
    }

    /** @return array<string, mixed>|null */
    private function findOrderItem(int $orderItemId, int $orderId): ?array
    {
        $orderItemsTable = $this->orderItemsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $orderItemsTable);
        $nameCol = isset($cols['name']) ? 'name' : 'item_name';
        $prodCol = isset($cols['product_id']) ? '`product_id`, ' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `order_id`, {$prodCol}`{$nameCol}` AS `product_name`, `sku`, `quantity` "
            . "FROM `{$orderItemsTable}` WHERE `id` = :item_id LIMIT 1"
        );
        $stmt->execute([':item_id' => $orderItemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && (int) $row['order_id'] === $orderId ? $row : null;
    }

    private function buildComplaintSelectColumns(string $alias): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->complaintsTable());
        $wanted = [
            'id', 'complaint_number', 'rma_number', 'order_id', 'customer_id',
            'ticket_no', 'status', 'resolution_type', 'preferred_solution',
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

    private function complaintsTable(): string
    {
        return $this->tablePrefix . 'mod_complaints_records';
    }

    private function complaintItemsTable(): string
    {
        return $this->tablePrefix . 'mod_complaint_items_records';
    }

    private function ordersTable(): string
    {
        return $this->tablePrefix . 'mod_orders_records';
    }

    private function orderItemsTable(): string
    {
        return $this->tablePrefix . 'mod_order_items_records';
    }
}
