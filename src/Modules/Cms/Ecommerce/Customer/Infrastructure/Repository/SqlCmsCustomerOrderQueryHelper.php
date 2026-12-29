<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsB2bCorporatePolicyService;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsShippingAndPaymentMethodRepository;
use App\Modules\Cms\Ecommerce\Customer\Domain\Model\CmsCustomer;
use PDO;

/**
 * Executes verified-customer order queries with strict e-mail ownership and BOLA/IDOR enforcement.
 *
 * @package App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository
 */
final readonly class SqlCmsCustomerOrderQueryHelper
{
    private const string SELECT_ORDER_COLS =
        'SELECT `id`, `order_number`, `user_id`, `order_type`, `status`, `company_id`, '
        . '`contact_id`, `billing_address`, `shipping_address`, `shipping_method`, '
        . '`shipping_cost_gross`, `payment_method`, `payment_status`, `total_net`, `total_tax`, '
        . '`total_gross`, `currency`, `customer_note`, `created_at` ';

    private const string SELECT_ITEM_COLS =
        'SELECT `id`, `order_id`, `item_type`, `product_id`, `variant_id`, `service_id`, '
        . '`sku`, `name`, `unit_price_net`, `unit_price_gross`, `tax_rate`, `quantity`, '
        . '`total_gross`, `attributes_snapshot` ';

    public function __construct(
        private PDO $pdo,
        private SqlCmsCustomerRepository $customerRepository
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function getCustomerOrders(int $customerId, int $limit = 50, int $offset = 0): array
    {
        $customer = $this->resolveVerifiedActiveCustomer($customerId);
        if ($customer === null) {
            return [];
        }
        $ordersTable = CmsTierContext::tier()->moduleTable('orders');
        $itemsTable = CmsTierContext::tier()->moduleTable('order_items');
        $sharedEmailsTable = CmsTierContext::tier()->coreTable('record_shared_emails');
        $sharedEmail = $this->resolveSharedEmailIfSupported($customer);
        $whereSql = $sharedEmail !== null
            ? "(o.`user_id` = :user_id OR EXISTS (SELECT 1 FROM `{$sharedEmailsTable}` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' AND se.`record_id` = o.`id`))"
            : 'o.`user_id` = :user_id';
        $whereSql .= $this->buildOnDemandLeaseClause('o.`id`', $customerId);
        $stmt = $this->pdo->prepare(
            "SELECT o.`id`, o.`order_number`, o.`created_at`, o.`status`, o.`payment_status`,
                    o.`total_gross`, o.`currency`, COUNT(i.`id`) AS `items_count`
             FROM `{$ordersTable}` o
             LEFT JOIN `{$itemsTable}` i ON i.`order_id` = o.`id`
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
        $customer = $this->resolveVerifiedActiveCustomer($customerId);
        if ($customer === null) {
            return 0;
        }
        $ordersTable = CmsTierContext::tier()->moduleTable('orders');
        $sharedEmailsTable = CmsTierContext::tier()->coreTable('record_shared_emails');
        $sharedEmail = $this->resolveSharedEmailIfSupported($customer);
        $whereSql = $sharedEmail !== null
            ? "(`user_id` = :user_id OR EXISTS (SELECT 1 FROM `{$sharedEmailsTable}` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' "
                . "AND se.`record_id` = `{$ordersTable}`.`id`))"
            : '`user_id` = :user_id';
        $whereSql .= $this->buildOnDemandLeaseClause("`{$ordersTable}`.`id`", $customerId);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `{$ordersTable}` WHERE {$whereSql}");
        $stmt->bindValue(':user_id', $customerId, PDO::PARAM_INT);
        if ($sharedEmail !== null) {
            $stmt->bindValue(':semail', $sharedEmail, PDO::PARAM_STR);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function getCustomerOrderById(int $customerId, int $orderId): ?array
    {
        $customer = $this->resolveVerifiedActiveCustomer($customerId);
        if ($customer === null) {
            return null;
        }
        $sharedEmailsTable = CmsTierContext::tier()->coreTable('record_shared_emails');
        $sharedEmail = $this->resolveSharedEmailIfSupported($customer);
        $whereSql = $sharedEmail !== null
            ? "`id` = :oid AND (`user_id` = :uid OR EXISTS (SELECT 1 FROM `{$sharedEmailsTable}` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' AND se.`record_id` = :oid2))"
            : '`id` = :oid AND `user_id` = :uid';
        $whereSql .= $this->buildOnDemandLeaseClause('`id`', $customerId);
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
        $order['carrier_url'] = (new SqlCmsShippingAndPaymentMethodRepository($this->pdo))->resolveTrackingUrl(
            isset($order['carrier_url']) ? (string) $order['carrier_url'] : null,
            isset($order['shipping_method']) ? (string) $order['shipping_method'] : null,
            isset($order['tracking_number']) ? (string) $order['tracking_number'] : null
        );
        $itemsTable = CmsTierContext::tier()->moduleTable('order_items');
        $itemsStmt = $this->pdo->prepare(
            self::SELECT_ITEM_COLS . "FROM `{$itemsTable}` WHERE `order_id` = :oid ORDER BY `id` ASC"
        );
        $itemsStmt->execute([':oid' => $orderId]);
        $order['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        return $order;
    }

    /** @return array<string, mixed>|null */
    public function getOrderById(int $orderId): ?array
    {
        $ordersTable = CmsTierContext::tier()->moduleTable('orders');
        $itemsTable = CmsTierContext::tier()->moduleTable('order_items');
        $stmt = $this->pdo->prepare(self::SELECT_ORDER_COLS . "FROM `{$ordersTable}` WHERE `id` = :oid LIMIT 1");
        $stmt->execute([':oid' => $orderId]);
        /** @var array<string, mixed>|false $order */
        $order = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return null;
        }
        $itemsStmt = $this->pdo->prepare(
            self::SELECT_ITEM_COLS . "FROM `{$itemsTable}` WHERE `order_id` = :oid ORDER BY `id` ASC"
        );
        $itemsStmt->execute([':oid' => $orderId]);
        $order['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        return $order;
    }

    private function resolveVerifiedActiveCustomer(int $customerId): ?CmsCustomer
    {
        if (!SqlCmsCustomerEmailVerificationRepository::isCustomerEmailVerified($this->pdo, $customerId)) {
            return null;
        }
        $customer = $this->customerRepository->findById($customerId);
        $invalid = $customer !== null
            && (!$customer->isActive || $customer->isUnverifiedGuest() || !$customer->emailVerified);
        if ($invalid) {
            return null;
        }

        return $customer ?? new CmsCustomer($customerId, '', '', '');
    }

    private function resolveSharedEmailIfSupported(CmsCustomer $customer): ?string
    {
        $sharedEmailsTable = CmsTierContext::tier()->coreTable('record_shared_emails');
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $sharedEmailsTable) === []) {
            return null;
        }

        return $customer->email !== '' && $customer->canAccessAuthenticatedAccount()
            ? $customer->verifiedEmail()
            : null;
    }

    private function selectOrdersSql(): string
    {
        $ordersTable = CmsTierContext::tier()->moduleTable('orders');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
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
            . '`total_gross`, `currency`, `customer_note`, `created_at`' . $extra . ' '
            . "FROM `{$ordersTable}` ";
    }

    /** @return ?array<string, mixed> */
    private function findCompanyVisibleOrder(int $customerId, int $orderId): ?array
    {
        $companyIds = (new CmsB2bCorporatePolicyService($this->pdo))->resolveCompanyVisibilityIds($customerId);
        if ($companyIds === []) {
            return null;
        }
        $ordCols = SqlTableSchemaHelper::getTableColumns($this->pdo, CmsTierContext::tier()->moduleTable('orders'));
        $accessSql = isset($ordCols['special_access']) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare($this->selectOrdersSql() . "WHERE `id` = :oid{$accessSql} LIMIT 1");
        $stmt->execute([':oid' => $orderId]);
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        $ordCompanyId = is_array($candidate) && !empty($candidate['company_id']) ? (int) $candidate['company_id'] : 0;

        return ($ordCompanyId > 0 && in_array($ordCompanyId, $companyIds, true)) ? $candidate : null;
    }

    private function buildOnDemandLeaseClause(string $orderIdExpr, int $customerId): string
    {
        $tier = CmsTierContext::tier();
        $leasesTable = $tier->coreTable('ephemeral_leases');
        $recsTable = $tier->coreTable('ephemeral_lease_records');
        $enforce = (new TierResidencyPolicy($this->pdo))->isOnDemandTier($tier, $this->pdo)
            && SqlTableSchemaHelper::tableExists($this->pdo, $leasesTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $recsTable);
        if (!$enforce) {
            return '';
        }
        $now = $this->pdo->quote(gmdate('Y-m-d H:i:s.u'));
        $safeUid = max(0, $customerId);

        return " AND EXISTS (SELECT 1 FROM `{$recsTable}` lr "
            . "INNER JOIN `{$leasesTable}` l ON l.`lease_uuid` = lr.`lease_uuid` "
            . "WHERE lr.`module_name` IN ('orders', 'cms_orders') AND lr.`record_id` = {$orderIdExpr} "
            . "AND l.`actor_id` = {$safeUid} AND l.`status` = 'ready' AND l.`special_access` = 1 "
            . "AND l.`expires_at` > {$now} AND lr.`expires_at` > {$now})";
    }
}
