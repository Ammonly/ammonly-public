<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Tier-local System-Plane SQL persistence repository backing `/api/v1/system/sync/commerce`
 * across isolated `cms` (`t3_`) and `workspace` (`t2_`) MariaDB nodes.
 */
final readonly class SqlCommerceSystemSyncRepository
{
    private SqlCmsCustomerSyncHelper $customerHelper;
    private SqlCmsSalesSyncSchemaInspector $schema;
    private SqlCmsOrderSyncRepository $orderRepo;
    private SqlCommerceInquirySystemSyncHelper $inquiryHelper;
    private SqlCmsCartSyncRepository $cartRepo;
    private WorkspaceIdentityResolverService $identityResolver;

    public function __construct(
        private PDO $pdo,
    ) {
        $this->identityResolver = new WorkspaceIdentityResolverService($this->pdo);
        $this->customerHelper = new SqlCmsCustomerSyncHelper($this->pdo, $this->identityResolver);
        $this->schema = new SqlCmsSalesSyncSchemaInspector($this->pdo, $this->customerHelper);
        $this->orderRepo = new SqlCmsOrderSyncRepository($this->pdo, $this->customerHelper);
        $inquiryRepo = new SqlCmsInquirySyncRepository($this->pdo, $this->schema);
        $this->inquiryHelper = new SqlCommerceInquirySystemSyncHelper($this->pdo, $this->schema, $inquiryRepo);
        $this->cartRepo = new SqlCmsCartSyncRepository($this->pdo, $this->schema);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function pullOrders(AppTier $tier, array $query): array
    {
        $id = isset($query['id']) && is_numeric($query['id']) ? (int) $query['id'] : 0;
        $orderNumber = trim((string) ($query['order_number'] ?? ''));
        $currency = strtoupper(trim((string) ($query['currency'] ?? '')));
        $limit = max(1, min(250, (int) ($query['limit'] ?? 100)));

        return $this->isCmsTier($tier)
            ? $this->pullCmsOrders($id, $orderNumber, $limit)
            : $this->pullWorkspaceOrders($id, $orderNumber, $currency, $limit);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function pullInquiries(AppTier $tier, array $query): array
    {
        return $this->inquiryHelper->pullInquiries($this->isCmsTier($tier), $query);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function pullCarts(AppTier $tier, array $query): array
    {
        $id = isset($query['id']) && is_numeric($query['id']) ? (int) $query['id'] : 0;
        $limit = max(1, min(250, (int) ($query['limit'] ?? 100)));
        if (!$this->isCmsTier($tier)) {
            return ['record' => $id > 0 ? $this->cartRepo->findCrmCartById($id) : null];
        }

        return $id > 0
            ? $this->pullSingleCmsCart($id)
            : ['ids' => $this->cartRepo->findUnsyncedIdentifiableCartIds($limit)];
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    public function mutateOrders(AppTier $tier, string $op, ?int $recordId, array $record, array $items): array
    {
        if ($this->isCmsTier($tier)) {
            $status = trim((string) ($record['status'] ?? ''));
            $ok = $recordId !== null && $recordId > 0 && $status !== ''
                && $this->orderRepo->updateShopOrderStatus($recordId, $status, (int) ($record['crm_order_id'] ?? 0));

            return ['record_id' => $ok ? $recordId : 0, 'updated' => $ok];
        }
        if ($op === 'delete' && $recordId !== null) {
            return ['record_id' => $this->orderRepo->upsertCrmOrderHeader(['special_access' => 3], $recordId)];
        }
        $targetId = $record !== []
            ? $this->orderRepo->upsertCrmOrderHeader($record, $recordId)
            : ($recordId ?? 0);
        if ($targetId > 0 && $items !== []) {
            $this->orderRepo->replaceWorkspaceOrderLineItems($targetId, $items);
        }

        return ['record_id' => $targetId];
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    public function mutateInquiries(AppTier $tier, string $op, ?int $recordId, array $record, array $messages): array
    {
        return $this->inquiryHelper->mutateInquiries($this->isCmsTier($tier), $op, $recordId, $record, $messages);
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    public function mutateCarts(
        AppTier $tier,
        string $op,
        ?int $recordId,
        array $record,
        array $items,
        int $idleMinutes = 45,
        int $limit = 100,
    ): array {
        return $this->isCmsTier($tier)
            ? $this->mutateCmsCart($op, $recordId, $record, $idleMinutes, $limit)
            : $this->mutateWorkspaceCart($op, $recordId, $record, $items);
    }

    /**
     * @param array<string, mixed> $party
     * @return array{workspace_company_id: ?int, workspace_contact_id: ?int}
     */
    public function resolveWorkspaceParty(array $party): array
    {
        $companyName = trim((string) ($party['company_name'] ?? ''));
        $vatId = trim((string) ($party['vat_id'] ?? ''));
        $first = trim((string) ($party['first_name'] ?? ''));
        $last = trim((string) ($party['last_name'] ?? ''));
        $email = WorkspaceIdentityResolverService::normalizeEmail((string) ($party['email'] ?? ''));
        $rawPhone = isset($party['phone']) ? trim((string) $party['phone']) : '';
        $phone = $rawPhone !== '' ? $rawPhone : null;

        $cmpId = ($companyName !== '' || $vatId !== '')
            ? $this->identityResolver->resolveOrCreateCompany(
                $companyName,
                $vatId,
                ['email' => $email, 'phone' => $phone]
            )
            : null;
        $cntId = ($email !== '' || $first !== '' || $last !== '')
            ? $this->identityResolver->resolveOrCreateContact($first, $last, $email, $phone, $cmpId, [])
            : null;

        return [
            'workspace_company_id' => $cmpId,
            'workspace_contact_id' => $cntId,
        ];
    }

    /**
     * @param list<array<string, mixed>> $specs
     * @return array<string, ?int>
     */
    public function resolveWorkspaceSkus(array $specs): array
    {
        $resolved = [];
        foreach ($specs as $spec) {
            $rawType = strtolower(trim((string) ($spec['item_type'] ?? 'product')));
            $type = $rawType === 'service' ? 'services' : 'products';
            $sku = trim((string) ($spec['sku'] ?? ''));
            if ($sku !== '') {
                $resolved[$type . ':' . $sku] = $this->findIdBySku(AppTier::workspace()->moduleTable($type), $sku);
            }
        }

        return $resolved;
    }

    /** @return array<string, mixed> */
    private function pullCmsOrders(int $id, string $orderNumber, int $limit): array
    {
        if ($id > 0) {
            $record = $this->orderRepo->findShopOrderWithLinks($id);
            if ($record !== null) {
                $record['_customer_party'] = $this->extractCmsOrderPartySummary($record);
            }

            return [
                'record' => $record,
                'items'  => $record !== null ? $this->orderRepo->findShopOrderItemsWithCrmLinks($id) : [],
            ];
        }
        if ($orderNumber !== '') {
            return ['record' => $this->orderRepo->findShopOrderForCrmOrder(0, $orderNumber)];
        }

        return [
            'ids'   => $this->orderRepo->findUnsyncedShopOrderIds($limit),
            'items' => $this->listOrderSummaries(AppTier::cms()->moduleTable('orders'), 'status', $limit),
        ];
    }

    /** @return array<string, mixed> */
    private function pullWorkspaceOrders(int $id, string $orderNumber, string $currency, int $limit): array
    {
        $wsOrders = AppTier::workspace()->moduleTable('orders');

        return match (true) {
            $currency !== ''    => ['currency_id' => $this->orderRepo->resolveCrmCurrencyId($currency)],
            $id > 0             => ['record' => $this->orderRepo->findCrmOrderById($id)],
            $orderNumber !== '' => ['record_id' => $this->orderRepo->findCrmOrderIdByNumber($orderNumber)],
            default             => ['items' => $this->listOrderSummaries($wsOrders, 'order_status', $limit)],
        };
    }

    /** @return array<string, mixed> */
    private function pullSingleCmsCart(int $id): array
    {
        $cart = $this->cartRepo->findShopCartById($id);
        if ($cart === null) {
            return ['record' => null, 'items' => []];
        }
        $uid = isset($cart['user_id']) ? (int) $cart['user_id'] : 0;
        $cid = isset($cart['company_id']) ? (int) $cart['company_id'] : 0;
        $cart['_user_summary'] = $uid > 0 ? $this->schema->findShopUserSummary($uid) : null;
        $cart['_company_summary'] = $cid > 0 ? $this->schema->findShopCompanySummary($cid) : null;

        return [
            'record' => $cart,
            'items'  => $this->enrichCmsCartItemSkus($this->cartRepo->fetchShopCartItems($id)),
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function mutateCmsCart(string $op, ?int $recordId, array $record, int $idleMinutes, int $limit): array
    {
        if ($op === 'promote_abandoned') {
            return [
                'abandoned_ids'    => $this->cartRepo->promoteAbandonedCarts($idleMinutes, $limit),
                'identifiable_ids' => $this->cartRepo->findUnsyncedIdentifiableCartIds($limit),
            ];
        }
        if ($recordId === null || $recordId <= 0) {
            return ['record_id' => 0];
        }
        $patch = $op === 'delete' ? ['special_access' => 3, 'cart_status' => 'archived'] : $record;
        $this->cartRepo->updateShopCartHeader($recordId, $patch);

        return ['record_id' => $recordId];
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function mutateWorkspaceCart(string $op, ?int $recordId, array $record, array $items): array
    {
        if ($op === 'delete' && $recordId !== null) {
            return ['record_id' => $this->cartRepo->upsertCrmCartHeader(['special_access' => 3], $recordId)];
        }
        $targetId = $record !== []
            ? $this->cartRepo->upsertCrmCartHeader($record, $recordId)
            : ($recordId ?? 0);
        if ($targetId > 0 && ($items !== [] || $record !== [])) {
            $currency = strtoupper(trim((string) ($record['currency'] ?? 'EUR')));
            $owner = max(1, (int) ($record['owner'] ?? 1));
            $this->cartRepo->replaceCrmCartInventory($targetId, $items, $currency, $owner);
        }

        return ['record_id' => $targetId];
    }

    private function isCmsTier(AppTier $tier): bool
    {
        return $tier->hasCapability('cms') || $tier->descriptor()->exposesGuestPlane();
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function extractCmsOrderPartySummary(array $order): array
    {
        $uid = isset($order['user_id']) ? (int) $order['user_id'] : 0;
        $cid = isset($order['company_id']) ? (int) $order['company_id'] : 0;
        $user = $uid > 0 ? ($this->schema->findShopUserSummary($uid) ?? []) : [];
        $company = $cid > 0 ? ($this->schema->findShopCompanySummary($cid) ?? []) : [];
        $billing = $this->decodeJsonMap($order['billing_address'] ?? null);
        $shipping = $this->decodeJsonMap($order['shipping_address'] ?? null);
        $companyName = $company['company_name'] ?? ($user['company_name'] ?? ($billing['company_name'] ?? ''));

        return [
            'email'        => (string) ($user['email'] ?? $billing['email'] ?? $shipping['email'] ?? ''),
            'first_name'   => (string) ($user['first_name'] ?? $billing['first_name'] ?? $shipping['first_name'] ?? ''),
            'last_name'    => (string) ($user['last_name'] ?? $billing['last_name'] ?? $shipping['last_name'] ?? ''),
            'phone'        => (string) ($user['phone'] ?? $billing['phone'] ?? $shipping['phone'] ?? ''),
            'company_name' => (string) $companyName,
            'vat_id'       => (string) ($company['vat_id'] ?? $user['vat_id'] ?? $billing['vat_id'] ?? ''),
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function enrichCmsCartItemSkus(array $items): array
    {
        foreach ($items as &$it) {
            if (!empty($it['sku'])) {
                continue;
            }
            $isService = ($it['item_type'] ?? 'product') === 'service';
            $tbl = AppTier::cms()->moduleTable($isService ? 'services' : 'products');
            $id = (int) ($isService ? ($it['service_id'] ?? 0) : ($it['product_id'] ?? 0));
            $it['sku'] = $id > 0 ? $this->lookupSku($tbl, $id) : null;
        }
        unset($it);

        return $items;
    }

    /** @return list<array<string, mixed>> */
    private function listOrderSummaries(string $table, string $statusCol, int $limit): array
    {
        if (!$this->schema->tableExists($table)) {
            return [];
        }
        $cols = array_values(array_intersect(
            ['id', 'order_number', $statusCol, 'special_access'],
            $this->schema->getColumns($table)
        ));
        if ($cols === []) {
            return [];
        }
        $stmt = $this->pdo->query(
            'SELECT `' . implode('`, `', $cols) . "` FROM `{$table}` ORDER BY `id` DESC LIMIT {$limit}"
        );

        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    private function lookupSku(string $table, int $id): ?string
    {
        if ($id <= 0 || !$this->schema->tableExists($table) || !$this->schema->hasColumn($table, 'sku')) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT `sku` FROM `{$table}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $val = trim((string) ($stmt->fetchColumn() ?: ''));

        return $val !== '' ? $val : null;
    }

    private function findIdBySku(string $table, string $sku): ?int
    {
        if (!$this->schema->tableExists($table) || !$this->schema->hasColumn($table, 'sku')) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT `id` FROM `{$table}` WHERE `sku` = :sku LIMIT 1");
        $stmt->execute([':sku' => $sku]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    /** @return array<string, mixed> */
    private function decodeJsonMap(mixed $raw): array
    {
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
