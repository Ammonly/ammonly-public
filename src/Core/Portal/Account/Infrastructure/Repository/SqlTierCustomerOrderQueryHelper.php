<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Portal\Account\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Core\Security\Identity\ActorEmailVerificationInspector;

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Sync\Vault\Infrastructure\Repository\OnDemandLeaseSqlClauseBuilder;
use App\Core\Commerce\Cart\Application\Service\CmsB2bCorporatePolicyService;
use App\Core\Commerce\Checkout\Infrastructure\Repository\SqlTierShippingAndPaymentMethodRepository;
use App\Core\Portal\Account\Domain\Model\CmsCustomer;
use App\Core\Tier\Application\Service\ActiveTierContext;
use DateTimeImmutable;
use PDO;

/** Executes verified-customer order queries with strict e-mail ownership and BOLA/IDOR enforcement. */
final readonly class SqlTierCustomerOrderQueryHelper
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
        private SqlTierCustomerRepository $customerRepository
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function getCustomerOrders(int $customerId, int $limit = 50, int $offset = 0): array
    {
        $customer = $this->resolveVerifiedActiveCustomer($customerId);
        if ($customer === null) {
            return [];
        }
        $ordersTable = ActiveTierContext::tier()->moduleTable('orders');
        $itemsTable = ActiveTierContext::tier()->moduleTable('order_items');
        $sharedEmailsTable = ActiveTierContext::tier()->coreTable('record_shared_emails');
        $sharedEmail = $this->resolveSharedEmailIfSupported($customer);
        $whereSql = $sharedEmail !== null
            ? "(o.`user_id` = :user_id OR EXISTS (SELECT 1 FROM `{$sharedEmailsTable}` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' AND se.`record_id` = o.`id`))"
            : 'o.`user_id` = :user_id';
        $whereSql .= $this->buildOnDemandLeaseClause('o.`id`', 'o.`is_ephemeral`', $customerId);
        $stmt = $this->pdo->prepare(
            "SELECT o.`id`, o.`order_number`, o.`created_at`, o.`status`, o.`payment_status`,
                    o.`total_gross`, o.`currency`, o.`shipping_address`, COUNT(i.`id`) AS `items_count`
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
        $ordersTable = ActiveTierContext::tier()->moduleTable('orders');
        $sharedEmailsTable = ActiveTierContext::tier()->coreTable('record_shared_emails');
        $sharedEmail = $this->resolveSharedEmailIfSupported($customer);
        $whereSql = $sharedEmail !== null
            ? "(`user_id` = :user_id OR EXISTS (SELECT 1 FROM `{$sharedEmailsTable}` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' "
                . "AND se.`record_id` = `{$ordersTable}`.`id`))"
            : '`user_id` = :user_id';
        $whereSql .= $this->buildOnDemandLeaseClause(
            "`{$ordersTable}`.`id`", "`{$ordersTable}`.`is_ephemeral`", $customerId
        );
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
        $sharedEmailsTable = ActiveTierContext::tier()->coreTable('record_shared_emails');
        $sharedEmail = $this->resolveSharedEmailIfSupported($customer);
        $whereSql = $sharedEmail !== null
            ? "`id` = :oid AND (`user_id` = :uid OR EXISTS (SELECT 1 FROM `{$sharedEmailsTable}` se "
                . "WHERE se.`email` = :semail AND se.`module_name` = 'orders' AND se.`record_id` = :oid2))"
            : '`id` = :oid AND `user_id` = :uid';
        $whereSql .= $this->buildOnDemandLeaseClause('`id`', '`is_ephemeral`', $customerId);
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
        $order['carrier_url'] = (new SqlTierShippingAndPaymentMethodRepository($this->pdo))->resolveTrackingUrl(
            isset($order['carrier_url']) ? (string) $order['carrier_url'] : null,
            isset($order['shipping_method']) ? (string) $order['shipping_method'] : null,
            isset($order['tracking_number']) ? (string) $order['tracking_number'] : null
        );
        $itemsTable = ActiveTierContext::tier()->moduleTable('order_items');
        $itemsStmt = $this->pdo->prepare(
            self::SELECT_ITEM_COLS . "FROM `{$itemsTable}` WHERE `order_id` = :oid ORDER BY `id` ASC"
        );
        $itemsStmt->execute([':oid' => $orderId]);
        $order['items'] = $this->enrichOrderItemsWithSafeCatalogSlugs(
            $itemsStmt->fetchAll(PDO::FETCH_ASSOC), $customer
        );

        return $order;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function enrichOrderItemsWithSafeCatalogSlugs(array $items, CmsCustomer $customer): array
    {
        if ($items === []) {
            return [];
        }
        [$productIds, $serviceIds] = $this->collectOrderItemTargetIds($items);
        $visitorCtx = [
            'is_authenticated' => true, 'user_id' => $customer->id, 'is_customer' => true,
            'email_verified' => $customer->emailVerified, 'is_verified_b2b' => $customer->b2bMembershipVerified,
            'is_b2b' => $customer->b2bMembershipVerified, 'profile_id' => $customer->profileId,
            'access_id' => $customer->accessId,
        ];
        $prodSlugs = $this->fetchPurchasableEntitySlugs('products', $productIds, $visitorCtx);
        $svcSlugs = $this->fetchPurchasableEntitySlugs('services', $serviceIds, $visitorCtx);
        foreach ($items as $idx => $it) {
            $isSvc = ($it['item_type'] ?? 'product') === 'service';
            $pid = (int) ($it['product_id'] ?? 0);
            $sid = (int) ($it['service_id'] ?? 0);
            $items[$idx]['product_slug'] = !$isSvc ? ($prodSlugs[$pid] ?? null) : null;
            $items[$idx]['service_slug'] = $isSvc ? ($svcSlugs[$sid] ?? null) : null;
        }
        return $items;
    }

    /** @param list<array<string, mixed>> $items @return array{0: list<int>, 1: list<int>} */
    private function collectOrderItemTargetIds(array $items): array
    {
        [$products, $services] = [[], []];
        foreach ($items as $it) {
            if (($it['item_type'] ?? 'product') === 'service') {
                $sid = (int) ($it['service_id'] ?? 0);
                $sid > 0 && ($services[$sid] = $sid);
            } else {
                $pid = (int) ($it['product_id'] ?? 0);
                $pid > 0 && ($products[$pid] = $pid);
            }
        }
        return [array_values($products), array_values($services)];
    }

    /** @param list<int> $ids @param array<string, mixed> $visitorCtx @return array<int, string> */
    private function fetchPurchasableEntitySlugs(string $module, array $ids, array $visitorCtx): array
    {
        $table = ActiveTierContext::tier()->moduleTable($module);
        $cols = $ids !== [] ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
        if (!isset($cols['slug'], $cols['is_for_sale'], $cols['special_access'])) {
            return [];
        }
        [$sql, $params] = $this->buildPurchasableSlugQuery($table, $cols, $ids);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $policy = new TierVisibilityAccessPolicy();
        $slugs = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = trim((string) ($row['slug'] ?? ''));
            if ($slug !== '' && $this->isCatalogRowAccessible($row, $policy, $visitorCtx)) {
                $slugs[(int) $row['id']] = $slug;
            }
        }
        return $slugs;
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<int>            $ids
     * @return array{0: string, 1: array<string, int|string>}
     */
    private function buildPurchasableSlugQuery(string $table, array $cols, array $ids): array
    {
        $catTable = ActiveTierContext::tier()->moduleTable('categories');
        $catCols = isset($cols['category_id']) ? SqlTableSchemaHelper::getTableColumns($this->pdo, $catTable) : [];
        $qTbl = SqlIdentifierValidator::quote($table);
        $viewExpr = isset($cols['view_access']) ? 'e.`view_access`' : "'guest' AS `view_access`";
        $catSelect = "0 AS `category_id`, 1 AS `cat_sa`, 'guest' AS `cat_va`";
        $joinSql = '';
        if (isset($catCols['special_access'])) {
            $qCat = SqlIdentifierValidator::quote($catTable);
            $catVa = isset($catCols['view_access']) ? 'c.`view_access`' : "'guest'";
            $catSelect = "e.`category_id`, c.`special_access` AS `cat_sa`, {$catVa} AS `cat_va`";
            $joinSql = "LEFT JOIN {$qCat} c ON c.`id` = e.`category_id` ";
        }
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        [$dateSql, $params, $phs] = ['', [], []];
        if (isset($cols['sale_start_date'])) {
            $dateSql .= ' AND (e.`sale_start_date` IS NULL OR e.`sale_start_date` <= :d1)';
            $params[':d1'] = $now;
        }
        if (isset($cols['sale_end_date'])) {
            $dateSql .= ' AND (e.`sale_end_date` IS NULL OR e.`sale_end_date` >= :d2)';
            $params[':d2'] = $now;
        }
        foreach ($ids as $i => $id) {
            $phs[] = ':eid_' . $i;
            $params[':eid_' . $i] = $id;
        }
        $sql = "SELECT e.`id`, e.`slug`, {$viewExpr}, {$catSelect} FROM {$qTbl} e {$joinSql}"
            . 'WHERE e.`id` IN (' . implode(', ', $phs) . ') '
            . "AND e.`is_for_sale` = 1 AND e.`special_access` = 1{$dateSql}";

        return [$sql, $params];
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $visitorCtx */
    private function isCatalogRowAccessible(array $row, TierVisibilityAccessPolicy $policy, array $visitorCtx): bool
    {
        if (!$policy->canAccess((string) ($row['view_access'] ?? 'guest'), $visitorCtx)) {
            return false;
        }
        return empty($row['category_id'])
            || (((int) ($row['cat_sa'] ?? 1)) === 1
                && $policy->canAccess((string) ($row['cat_va'] ?? 'guest'), $visitorCtx));
    }

    /** @return array<string, mixed>|null */
    public function getOrderById(int $orderId): ?array
    {
        $ordersTable = ActiveTierContext::tier()->moduleTable('orders');
        $itemsTable = ActiveTierContext::tier()->moduleTable('order_items');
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
        if (!ActorEmailVerificationInspector::isCustomerEmailVerified($this->pdo, $customerId)) {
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
        $sharedEmailsTable = ActiveTierContext::tier()->coreTable('record_shared_emails');
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $sharedEmailsTable) === []) {
            return null;
        }

        return $customer->email !== '' && $customer->canAccessAuthenticatedAccount()
            ? $customer->verifiedEmail() : null;
    }

    private function selectOrdersSql(): string
    {
        $ordersTable = ActiveTierContext::tier()->moduleTable('orders');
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
        $ordCols = SqlTableSchemaHelper::getTableColumns($this->pdo, ActiveTierContext::tier()->moduleTable('orders'));
        $accessSql = isset($ordCols['special_access']) ? ' AND `special_access` = 1' : '';
        $leaseSql = $this->buildOnDemandLeaseClause('`id`', '`is_ephemeral`', $customerId, $companyIds);
        $stmt = $this->pdo->prepare($this->selectOrdersSql() . "WHERE `id` = :oid{$accessSql}{$leaseSql} LIMIT 1");
        $stmt->execute([':oid' => $orderId]);
        $candidate = $stmt->fetch(PDO::FETCH_ASSOC);
        $ordCompanyId = is_array($candidate) && !empty($candidate['company_id']) ? (int) $candidate['company_id'] : 0;

        return ($ordCompanyId > 0 && in_array($ordCompanyId, $companyIds, true)) ? $candidate : null;
    }

    /** @param int|list<int>|null $companyId */
    private function buildOnDemandLeaseClause(
        string $orderIdExpr, string $isEphemeralExpr, int $customerId, int|array|null $companyId = null,
    ): string {
        return OnDemandLeaseSqlClauseBuilder::buildClause(
            $this->pdo, ActiveTierContext::tier(), 'orders', $orderIdExpr, $isEphemeralExpr, $customerId, $companyId
        );
    }
}
