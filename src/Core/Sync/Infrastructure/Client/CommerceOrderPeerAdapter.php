<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;
use App\Core\Sync\Infrastructure\Repository\HttpCmsOrderResponseMapper;

/**
 * System-Plane (`/api/v1/system/sync/commerce`) order synchronization adapter for `HttpCmsOrderSyncRepository`.
 */
final class CommerceOrderPeerAdapter
{
    /** @var array<int, list<array<string, mixed>>> */
    private array $prefetchedItems = [];

    public function __construct(
        private readonly ?CommercePeerHttpGateway $crmGateway,
        private readonly ?CommercePeerHttpGateway $shopGateway,
        private readonly HttpCmsOrderResponseMapper $mapper = new HttpCmsOrderResponseMapper(),
    ) {
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveCompany(string $name, string $vatId, array $cleanData): ?int
    {
        return $this->crmGateway?->resolveWorkspaceParty([
            'company_name' => $name,
            'vat_id'       => $vatId,
        ] + WorkspaceIdentityResolverService::stripSensitiveKeys($cleanData))['workspace_company_id'];
    }

    public function resolveContact(string $first, string $last, string $email, ?string $phone): ?int
    {
        return $this->crmGateway?->resolveWorkspaceParty([
            'first_name' => $first,
            'last_name'  => $last,
            'email'      => $email,
            'phone'      => $phone,
        ])['workspace_contact_id'];
    }

    /** @return array<string, mixed>|null */
    public function fetchShopOrder(int $shopOrderId): ?array
    {
        if ($this->shopGateway === null) {
            return null;
        }
        $res = $this->shopGateway->pull('orders', ['id' => $shopOrderId]);
        $order = $res['ok'] && is_array($res['data']['record'] ?? null) ? $res['data']['record'] : null;
        if ($order !== null && is_array($res['data']['items'] ?? null)) {
            $this->prefetchedItems[$shopOrderId] = array_values(array_filter($res['data']['items'], 'is_array'));
        }

        return $order !== null ? $this->enrichWorkspaceCustomerLinks($order) : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchShopOrderItems(int $shopOrderId, bool $crmIsLocal): array
    {
        if ($this->shopGateway === null) {
            return [];
        }
        $items = $this->prefetchedItems[$shopOrderId] ?? null;
        unset($this->prefetchedItems[$shopOrderId]);
        if ($items === null) {
            $res = $this->shopGateway->pull('orders', ['id' => $shopOrderId]);
            $items = $res['ok'] && is_array($res['data']['items'] ?? null)
                ? array_values(array_filter($res['data']['items'], 'is_array'))
                : [];
        }

        return $crmIsLocal ? $items : $this->enrichItemsWithRemoteWorkspaceSkus($items);
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function enrichWorkspaceCustomerLinks(array $order): array
    {
        $party = is_array($order['_customer_party'] ?? null) ? $order['_customer_party'] : [];
        unset($order['_customer_party']);
        $hasLinks = !empty($order['workspace_company_id']) || !empty($order['workspace_contact_id']);
        if ($hasLinks || $party === [] || $this->crmGateway === null) {
            return $order;
        }
        $resolved = $this->crmGateway->resolveWorkspaceParty($party);
        $order['workspace_company_id'] = $resolved['workspace_company_id'];
        $order['workspace_contact_id'] = $resolved['workspace_contact_id'];

        return $order;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public function enrichItemsWithRemoteWorkspaceSkus(array $items): array
    {
        if ($items === [] || $this->crmGateway === null) {
            return $items;
        }
        $specs = [];
        foreach ($items as $it) {
            $sku = trim((string) ($it['sku'] ?? ''));
            if ($sku !== '') {
                $specs[] = ['item_type' => (string) ($it['item_type'] ?? 'product'), 'sku' => $sku];
            }
        }
        $skuMap = $this->crmGateway->resolveWorkspaceSkus($specs);
        foreach ($items as &$it) {
            $isService = ($it['item_type'] ?? 'product') === 'service';
            $sku = trim((string) ($it['sku'] ?? ''));
            $key = ($isService ? 'services:' : 'products:') . $sku;
            if ($sku !== '' && isset($skuMap[$key])) {
                $it[$isService ? 'workspace_service_id' : 'workspace_product_id'] = $skuMap[$key];
            }
        }
        unset($it);

        return $items;
    }

    /** @return array<string, mixed>|null */
    public function fetchCrmOrderById(int $crmOrderId): ?array
    {
        $res = $this->crmGateway?->pull('orders', ['id' => $crmOrderId]);

        return ($res !== null && $res['ok'] && is_array($res['data']['record'] ?? null))
            ? $res['data']['record']
            : null;
    }

    public function findCrmOrderIdByNumber(string $normNumber): ?int
    {
        $res = $this->crmGateway?->pull('orders', ['order_number' => $normNumber]);
        $id = ($res !== null && $res['ok']) ? (int) ($res['data']['record_id'] ?? 0) : 0;

        return $id > 0 ? $id : null;
    }

    /** @return array<string, mixed>|null */
    public function fetchShopOrderByNumber(string $normNumber): ?array
    {
        $res = $this->shopGateway?->pull('orders', ['order_number' => $normNumber]);

        return ($res !== null && $res['ok'] && is_array($res['data']['record'] ?? null))
            ? $res['data']['record']
            : null;
    }

    public function resolveCurrencyId(string $currencyCode): int
    {
        $code = strtoupper(trim($currencyCode)) ?: 'EUR';
        $res = $this->crmGateway?->pull('orders', ['currency' => $code]);
        $id = ($res !== null && $res['ok']) ? (int) ($res['data']['currency_id'] ?? 0) : 0;

        return $id > 0 ? $id : 1;
    }

    /** @param array<string, mixed> $headerData */
    public function upsertCrmHeader(array $headerData, ?int $existingCrmOrderId): int
    {
        $res = $this->crmGateway?->push('orders', 'upsert', [
            'record_id' => $existingCrmOrderId,
            'record'    => $headerData,
        ]);

        return ($res !== null && $res['ok']) ? (int) ($res['data']['record_id'] ?? ($existingCrmOrderId ?? 0)) : 0;
    }

    /** @param list<array<string, mixed>> $lineItemRows */
    public function replaceCrmLineItems(int $workspaceOrderId, array $lineItemRows): int
    {
        $res = $this->crmGateway?->push('orders', 'upsert', [
            'record_id' => $workspaceOrderId,
            'items'     => $lineItemRows,
        ]);

        return ($res !== null && $res['ok']) ? count($lineItemRows) : 0;
    }

    public function updateShopStatus(int $shopOrderId, string $newStatus, int $crmOrderId): bool
    {
        $res = $this->shopGateway?->push('orders', 'upsert', [
            'record_id' => $shopOrderId,
            'record'    => ['status' => $newStatus, 'crm_order_id' => $crmOrderId],
        ]);

        return $res !== null && $res['ok'] && !empty($res['data']['updated']);
    }

    /** @return list<int> */
    public function findUnsyncedShopOrderIds(int $limit): array
    {
        $res = $this->shopGateway?->pull('orders', ['limit' => max(1, $limit)]);
        $ids = ($res !== null && $res['ok'] && is_array($res['data']['ids'] ?? null)) ? $res['data']['ids'] : [];

        return array_values(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0));
    }

    /** @return list<array{cms_order_id: int, workspace_order_id: int, cms_status: string, workspace_status: string}> */
    public function findLinkedOrderPairs(int $limit): array
    {
        $sRes = $this->shopGateway?->pull('orders', ['limit' => max(1, $limit)]);
        $cRes = $this->crmGateway?->pull('orders', ['limit' => max(1, $limit)]);
        $sRows = ($sRes !== null && $sRes['ok'] && is_array($sRes['data']['items'] ?? null))
            ? $sRes['data']['items']
            : [];
        $cRows = ($cRes !== null && $cRes['ok'] && is_array($cRes['data']['items'] ?? null))
            ? $cRes['data']['items']
            : [];

        return $this->mapper->correlateRemoteOrderPairs($sRows, $cRows);
    }
}
