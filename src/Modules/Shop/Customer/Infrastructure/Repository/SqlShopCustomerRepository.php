<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Session\Infrastructure\Handler\SessionLifecycleArchiver;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Customer\Domain\Model\ShopCustomer;
use App\Modules\Shop\Customer\Domain\Repository\ShopCustomerRepositoryInterface;
use App\Modules\User\Infrastructure\Repository\SqlUserColumnCapabilityInspector;
use DateTimeImmutable;
use PDO;

/**
 * SQL persistence repository for customer accounts and strictly-scoped customer orders.
 *
 * Implements strict BOLA/IDOR protection by scoping all queries to the authenticated customer ID.
 *
 * @package App\Modules\Shop\Customer\Infrastructure\Repository
 */
final readonly class SqlShopCustomerRepository implements ShopCustomerRepositoryInterface
{
    private const string SELECT_ORDERS =
        'SELECT `id`, `order_number`, `user_id`, `order_type`, `status`, `company_id`, '
        . '`contact_id`, `billing_address`, `shipping_address`, `shipping_method`, '
        . '`shipping_cost_gross`, `payment_method`, `payment_status`, `total_net`, `total_tax`, '
        . '`total_gross`, `currency`, `crm_order_id`, `customer_note`, `created_at` '
        . 'FROM `s_mod_orders_records` ';

    private const string SELECT_ORDER_ITEMS =
        'SELECT `id`, `order_id`, `item_type`, `product_id`, `variant_id`, `service_id`, '
        . '`sku`, `name`, `unit_price_net`, `unit_price_gross`, `tax_rate`, `quantity`, '
        . '`total_gross`, `attributes_snapshot` FROM `s_mod_order_items_records` ';

    public function __construct(private PDO $pdo)
    {
    }

    private const string SQL_SPECIAL_ACCESS = ' AND `special_access` = 1';

    public function findByEmail(string $email): ?ShopCustomer
    {
        $access = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, self::USERS_TABLE, 'special_access')
            ? self::SQL_SPECIAL_ACCESS : '';
        $stmt = $this->pdo->prepare(
            $this->selectUsersSql() . "WHERE `email` = :email AND `is_active` = 1{$access} LIMIT 1"
        );
        $stmt->execute([':email' => strtolower(trim($email))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrateCustomer($row) : null;
    }

    public function findById(int $id): ?ShopCustomer
    {
        $access = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, self::USERS_TABLE, 'special_access')
            ? self::SQL_SPECIAL_ACCESS : '';
        $stmt = $this->pdo->prepare(
            $this->selectUsersSql() . "WHERE `id` = :id AND `is_active` = 1{$access} LIMIT 1"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrateCustomer($row) : null;
    }

    private const string USERS_TABLE = 's_mod_users_records';

    private function selectUsersSql(): string
    {
        $authCol = SqlUserColumnCapabilityInspector::projectAuthModeColumn($this->pdo, self::USERS_TABLE);
        $statusCol = SqlUserColumnCapabilityInspector::projectStatusColumn($this->pdo, self::USERS_TABLE);
        $aiCol = SqlUserColumnCapabilityInspector::projectAiAgentColumn($this->pdo, self::USERS_TABLE);

        return 'SELECT `id`, `username`, `email`, `password_hash`, `first_name`, `last_name`, '
            . '`phone`, `company_name`, `vat_id`, `account_type`, `is_active`, `locale`, '
            . "`last_login_at`, `created_at`, {$authCol}, {$statusCol}, {$aiCol} FROM `s_mod_users_records` ";
    }

    public function create(ShopCustomer $customer): ShopCustomer
    {
        $hasTerms = $customer->termsAcceptedAt !== null;
        $hasStatus = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, self::USERS_TABLE, 'status');
        $extraCols = ($hasTerms ? ', `terms_accepted_at`' : '') . ($hasStatus ? ', `status`' : '');
        $extraVals = ($hasTerms ? ', :terms_accepted_at' : '') . ($hasStatus ? ', :status' : '');
        $stmt = $this->pdo->prepare(
            'INSERT INTO `s_mod_users_records`
             (`username`, `email`, `password_hash`, `first_name`, `last_name`, `phone`,
              `company_name`, `vat_id`, `account_type`, `is_active`, `locale`' . $extraCols . ')
             VALUES
             (:username, :email, :password_hash, :first_name, :last_name, :phone,
              :company_name, :vat_id, :account_type, :is_active, :locale' . $extraVals . ')'
        );

        $params = [
            ':username'      => $customer->username,
            ':email'         => strtolower(trim($customer->email)),
            ':password_hash' => $customer->passwordHash,
            ':first_name'    => $customer->firstName,
            ':last_name'     => $customer->lastName,
            ':phone'         => $customer->phone,
            ':company_name'  => $customer->companyName,
            ':vat_id'        => $customer->vatId,
            ':account_type'  => $customer->accountType,
            ':is_active'     => $customer->isActive ? 1 : 0,
            ':locale'        => $customer->locale,
        ];
        if ($hasTerms) {
            $params[':terms_accepted_at'] = $customer->termsAcceptedAt->format('Y-m-d H:i:s.u');
        }
        if ($hasStatus) {
            $params[':status'] = $customer->status;
        }
        $stmt->execute($params);

        $newId = (int) $this->pdo->lastInsertId();
        $customer->id = $newId;

        return $customer;
    }

    public function update(ShopCustomer $customer): bool
    {
        $hasStatus = SqlUserColumnCapabilityInspector::hasColumn($this->pdo, self::USERS_TABLE, 'status');
        $statusClause = $hasStatus ? ', `status` = :status' : '';
        $stmt = $this->pdo->prepare(
            'UPDATE `s_mod_users_records`
             SET `first_name` = :first_name, `last_name` = :last_name, `phone` = :phone,
                 `company_name` = :company_name, `vat_id` = :vat_id, `account_type` = :account_type,
                 `password_hash` = :password_hash' . $statusClause . '
             WHERE `id` = :id'
        );

        $params = [
            ':id'            => $customer->id,
            ':first_name'    => $customer->firstName,
            ':last_name'     => $customer->lastName,
            ':phone'         => $customer->phone,
            ':company_name'  => $customer->companyName,
            ':vat_id'        => $customer->vatId,
            ':account_type'  => $customer->accountType,
            ':password_hash' => $customer->passwordHash,
        ];
        if ($hasStatus) {
            $params[':status'] = $customer->status;
        }

        return $stmt->execute($params);
    }

    public function updateLastLogin(int $id): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE `s_mod_users_records` SET `last_login_at` = :now WHERE `id` = :id'
        );
        $stmt->execute([
            ':id' => $id,
            ':now' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }

    public function revokeOtherSessions(int $customerId, ?string $keepSessionToken = null): void
    {
        if ($customerId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_user_sessions') === []) {
            return;
        }
        SessionLifecycleArchiver::archiveUserSessions(
            $this->pdo,
            's_mod_user_sessions',
            $customerId,
            'password_changed',
            null,
            $keepSessionToken
        );
    }

    /**
     * Retrieves orders strictly belonging to authenticated customer ID (Anti-IDOR).
     *
     * @param int $customerId Authenticated customer ID.
     * @param int $limit Max rows.
     * @param int $offset Offset.
     * @return list<array<string, mixed>> Order summary records.
     */
    public function getCustomerOrders(int $customerId, int $limit = 50, int $offset = 0): array
    {
        $sharedEmail = $this->resolveActiveCustomerSharedEmail($customerId);
        $whereSql = $sharedEmail !== null
            ? "(o.`user_id` = :user_id OR EXISTS (SELECT 1 FROM `s_core_record_shared_emails` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' AND se.`record_id` = o.`id`))"
            : 'o.`user_id` = :user_id';
        $stmt = $this->pdo->prepare(
            "SELECT o.`id`, o.`order_number`, o.`created_at`, o.`status`, o.`payment_status`,
                    o.`total_gross`, o.`currency`, COUNT(i.`id`) AS `items_count`
             FROM `s_mod_orders_records` o
             LEFT JOIN `s_mod_order_items_records` i ON i.`order_id` = o.`id`
             WHERE {$whereSql}
             GROUP BY o.`id`
             ORDER BY o.`created_at` DESC
             LIMIT :lim OFFSET :off"
        );
        $stmt->bindValue(':user_id', $customerId, PDO::PARAM_INT);
        if ($sharedEmail !== null) {
            $stmt->bindValue(':semail', $sharedEmail, PDO::PARAM_STR);
        }
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function countCustomerOrders(int $customerId): int
    {
        $sharedEmail = $this->resolveActiveCustomerSharedEmail($customerId);
        $whereSql = $sharedEmail !== null
            ? "(`user_id` = :user_id OR EXISTS (SELECT 1 FROM `s_core_record_shared_emails` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' "
                . "AND se.`record_id` = `s_mod_orders_records`.`id`))"
            : '`user_id` = :user_id';
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `s_mod_orders_records` WHERE {$whereSql}");
        $stmt->bindValue(':user_id', $customerId, PDO::PARAM_INT);
        if ($sharedEmail !== null) {
            $stmt->bindValue(':semail', $sharedEmail, PDO::PARAM_STR);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /**
     * Retrieves single order detail strictly scoped to customer ID or verified shared email (Anti-IDOR).
     *
     * @return array<string, mixed>|null
     */
    public function getCustomerOrderById(int $customerId, int $orderId): ?array
    {
        $sharedEmail = $this->resolveActiveCustomerSharedEmail($customerId);
        $whereSql = $sharedEmail !== null
            ? "`id` = :oid AND (`user_id` = :uid OR EXISTS (SELECT 1 FROM `s_core_record_shared_emails` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' AND se.`record_id` = :oid2))"
            : '`id` = :oid AND `user_id` = :uid';
        $stmt = $this->pdo->prepare($this->selectOrdersSql() . "WHERE {$whereSql} LIMIT 1");
        $params = [':oid' => $orderId, ':uid' => $customerId];
        if ($sharedEmail !== null) {
            $params[':semail'] = $sharedEmail;
            $params[':oid2'] = $orderId;
        }
        $stmt->execute($params);
        /** @var array<string, mixed>|false $order */
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            $order = $this->findCompanyVisibleOrder($customerId, $orderId);
        }
        if ($order === null) {
            return null;
        }
        $order['carrier_url'] = (new SqlShopShippingAndPaymentMethodRepository($this->pdo))->resolveTrackingUrl(
            isset($order['carrier_url']) ? (string) $order['carrier_url'] : null,
            isset($order['shipping_method']) ? (string) $order['shipping_method'] : null,
            isset($order['tracking_number']) ? (string) $order['tracking_number'] : null
        );

        $itemsStmt = $this->pdo->prepare(
            self::SELECT_ORDER_ITEMS . 'WHERE `order_id` = :oid ORDER BY `id` ASC'
        );
        $itemsStmt->execute([':oid' => $orderId]);
        $order['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        return $order;
    }

    private function selectOrdersSql(): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records');
        $extra = '';
        $optionalCols = [
            'tracking_number', 'carrier_url', 'delivered_at', 'discount_gross', 'coupon_code',
            'shipping_tax_rate', 'ewallet_used_gross', 'paid_amount_gross',
            'vies_consultation_number', 'ksef_reference_number',
        ];
        foreach ($optionalCols as $opt) {
            if (isset($cols[$opt])) {
                $extra .= ', `' . $opt . '`';
            }
        }

        return 'SELECT `id`, `order_number`, `user_id`, `order_type`, `status`, `company_id`, '
            . '`contact_id`, `billing_address`, `shipping_address`, `shipping_method`, '
            . '`shipping_cost_gross`, `payment_method`, `payment_status`, `total_net`, `total_tax`, '
            . '`total_gross`, `currency`, `crm_order_id`, `customer_note`, `created_at`' . $extra . ' '
            . 'FROM `s_mod_orders_records` ';
    }

    /** @return ?array<string, mixed> */
    private function findCompanyVisibleOrder(int $customerId, int $orderId): ?array
    {
        $companyIds = (new \App\Modules\Shop\Cart\Application\Service\ShopB2bCorporatePolicyService($this->pdo))
            ->resolveCompanyVisibilityIds($customerId);
        if ($companyIds === []) {
            return null;
        }
        $ordCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records');
        $accessSql = isset($ordCols['special_access']) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            $this->selectOrdersSql() . "WHERE `id` = :oid{$accessSql} LIMIT 1"
        );
        $stmt->execute([':oid' => $orderId]);
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        $ordCompanyId = is_array($candidate) && !empty($candidate['company_id']) ? (int) $candidate['company_id'] : 0;

        return ($ordCompanyId > 0 && in_array($ordCompanyId, $companyIds, true)) ? $candidate : null;
    }

    private function resolveActiveCustomerSharedEmail(int $customerId): ?string
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_core_record_shared_emails') === []) {
            return null;
        }
        $customer = $this->findById($customerId);
        if ($customer === null || !$customer->canAuthenticateWithPassword()) {
            return null;
        }

        return strtolower(trim($customer->email)) ?: null;
    }

    /**
     * Retrieves order by ID without customer ID check (for admin or verified token callers).
     *
     * @param int $orderId Target order ID.
     * @return array<string, mixed>|null
     */
    public function getOrderById(int $orderId): ?array
    {
        $stmt = $this->pdo->prepare(self::SELECT_ORDERS . 'WHERE `id` = :oid LIMIT 1');
        $stmt->execute([':oid' => $orderId]);
        /** @var array<string, mixed>|false $order */
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return null;
        }
        $itemsStmt = $this->pdo->prepare(self::SELECT_ORDER_ITEMS . 'WHERE `order_id` = :oid ORDER BY `id` ASC');
        $itemsStmt->execute([':oid' => $orderId]);
        $order['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        return $order;
    }

    /** @param array<string, mixed> $r */
    private function hydrateCustomer(array $r): ShopCustomer
    {
        return new ShopCustomer(
            id: (int) $r['id'],
            username: (string) ($r['username'] ?? $r['email']),
            email: (string) $r['email'],
            passwordHash: (string) $r['password_hash'],
            firstName: $r['first_name'] !== null ? (string) $r['first_name'] : null,
            lastName: $r['last_name'] !== null ? (string) $r['last_name'] : null,
            phone: $r['phone'] !== null ? (string) $r['phone'] : null,
            companyName: $r['company_name'] !== null ? (string) $r['company_name'] : null,
            vatId: $r['vat_id'] !== null ? (string) $r['vat_id'] : null,
            accountType: (string) ($r['account_type'] ?? 'b2c'),
            isActive: (int) ($r['is_active'] ?? 1) === 1,
            locale: (string) ($r['locale'] ?? 'en-US'),
            lastLoginAt: !empty($r['last_login_at']) ? new DateTimeImmutable((string) $r['last_login_at']) : null,
            createdAt: !empty($r['created_at']) ? new DateTimeImmutable((string) $r['created_at']) : null,
            authMode: isset($r['auth_mode']) && is_string($r['auth_mode']) ? $r['auth_mode'] : 'local_and_sso',
            status: isset($r['status']) && is_string($r['status']) && $r['status'] !== ''
                ? $r['status']
                : ShopCustomer::STATUS_ACTIVE,
            isAiAgent: !empty($r['is_ai_agent'])
        );
    }
}
