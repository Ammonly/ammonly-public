<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\CrmIdentityResolverService;
use App\Core\Sync\Domain\Repository\ShopOrderSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\CrmIdentityRemoteClient;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;

/**
 * Topology-aware decorator for ShopOrderSyncRepositoryInterface:
 * uses local SQL when both `crm` and `shop` reside on the current database,
 * and bridges remote tier reads/mutations over authenticated `/api/v1/<tier>/engine/*` endpoints
 * when `crm` or `shop` runs on a separate physical server.
 */
final readonly class HttpShopOrderSyncRepository implements ShopOrderSyncRepositoryInterface
{
    private const string ENDPOINT_CRM_ORDERS = '/api/v1/crm/engine/orders';
    private const string ENDPOINT_CRM_CURRENCIES = '/api/v1/crm/engine/currencies';
    private const string ENDPOINT_SHOP_ORDERS = '/api/v1/shop/engine/shop_orders';

    private ?CrmIdentityRemoteClient $remoteIdentity;
    private HttpShopOrderResponseMapper $mapper;

    public function __construct(
        private ShopOrderSyncRepositoryInterface $localRepository,
        private ?TierRestApiClientInterface $crmApiClient = null,
        private ?TierRestApiClientInterface $shopApiClient = null,
        ?CrmIdentityRemoteClient $remoteIdentity = null,
        ?HttpShopOrderResponseMapper $mapper = null
    ) {
        $this->remoteIdentity = $remoteIdentity
            ?? ($crmApiClient !== null ? new CrmIdentityRemoteClient($crmApiClient) : null);
        $this->mapper = $mapper ?? new HttpShopOrderResponseMapper();
    }

    public function hasOrderTables(): bool
    {
        return $this->canAccessTier('crm') && $this->canAccessTier('shop');
    }

    public function canAccessTier(string $tier): bool
    {
        if ($this->localRepository->canAccessTier($tier)) {
            return true;
        }

        return match ($tier) {
            'crm' => $this->crmApiClient !== null,
            'shop' => $this->shopApiClient !== null,
            default => false,
        };
    }

    public function resolveOrCreateCrmCompany(string $name, string $vatId, array $cleanData): ?int
    {
        if ($this->localRepository->canAccessTier('crm') || $this->remoteIdentity === null) {
            return $this->localRepository->resolveOrCreateCrmCompany($name, $vatId, $cleanData);
        }

        return $this->remoteIdentity->resolveOrCreateCompany(
            $name,
            $vatId,
            CrmIdentityResolverService::normalizeVat($vatId),
            1,
            CrmIdentityResolverService::stripSensitiveKeys($cleanData)
        );
    }

    public function resolveOrCreateCrmContact(
        string $first,
        string $last,
        string $email,
        ?string $phone,
        ?int $crmCompanyId,
        array $cleanData
    ): ?int {
        if ($this->localRepository->canAccessTier('crm') || $this->remoteIdentity === null) {
            return $this->localRepository->resolveOrCreateCrmContact(
                $first,
                $last,
                $email,
                $phone,
                $crmCompanyId,
                $cleanData
            );
        }

        return $this->remoteIdentity->resolveOrCreateContact(
            $first,
            $last,
            CrmIdentityResolverService::normalizeEmail($email),
            $phone,
            $crmCompanyId,
            1,
            CrmIdentityResolverService::stripSensitiveKeys($cleanData)
        );
    }

    public function findShopOrderWithLinks(int $shopOrderId): ?array
    {
        if ($this->localRepository->canAccessTier('shop') || $this->shopApiClient === null) {
            return $this->localRepository->findShopOrderWithLinks($shopOrderId);
        }

        $res = $this->shopApiClient->get(self::ENDPOINT_SHOP_ORDERS . "/{$shopOrderId}");

        return $res->isSuccess() ? $this->mapper->unwrapRecord($res->data) : null;
    }

    public function findShopOrderItemsWithCrmLinks(int $shopOrderId): array
    {
        if ($this->localRepository->canAccessTier('shop') || $this->shopApiClient === null) {
            return $this->localRepository->findShopOrderItemsWithCrmLinks($shopOrderId);
        }

        $res = $this->shopApiClient->get('/api/v1/shop/engine/shop_order_items', ['order_id' => $shopOrderId]);

        return $res->isSuccess() ? $this->mapper->unwrapRecordList($res->data) : [];
    }

    public function findCrmOrderById(int $crmOrderId): ?array
    {
        if ($this->localRepository->canAccessTier('crm') || $this->crmApiClient === null) {
            return $this->localRepository->findCrmOrderById($crmOrderId);
        }

        $res = $this->crmApiClient->get(self::ENDPOINT_CRM_ORDERS . "/{$crmOrderId}");

        return $res->isSuccess() ? $this->mapper->unwrapRecord($res->data) : null;
    }

    public function findCrmOrderIdByNumber(string $orderNumber): ?int
    {
        if ($this->localRepository->canAccessTier('crm') || $this->crmApiClient === null) {
            return $this->localRepository->findCrmOrderIdByNumber($orderNumber);
        }
        $normNumber = trim($orderNumber);
        if ($normNumber === '') {
            return null;
        }

        return $this->mapper->findExactRemoteRecordId(
            $this->crmApiClient,
            self::ENDPOINT_CRM_ORDERS,
            ['search' => $normNumber],
            static fn(array $row): bool => trim((string) ($row['order_number'] ?? '')) === $normNumber
        );
    }

    public function findShopOrderForCrmOrder(int $crmOrderId, string $orderNumber, ?int $mappedShopId = null): ?array
    {
        if ($this->localRepository->canAccessTier('shop') || $this->shopApiClient === null) {
            return $this->localRepository->findShopOrderForCrmOrder($crmOrderId, $orderNumber, $mappedShopId);
        }

        $resolved = ($mappedShopId !== null && $mappedShopId > 0)
            ? $this->findShopOrderWithLinks($mappedShopId)
            : null;
        if ($resolved === null && trim($orderNumber) !== '') {
            $normNumber = trim($orderNumber);
            $res = $this->shopApiClient->get(self::ENDPOINT_SHOP_ORDERS, ['search' => $normNumber]);
            $list = $res->isSuccess() ? $this->mapper->unwrapRecordList($res->data) : [];
            foreach ($list as $row) {
                if (trim((string) ($row['order_number'] ?? '')) === $normNumber) {
                    $resolved = $row;
                    break;
                }
            }
        }

        return $resolved;
    }

    public function resolveCrmCurrencyId(string $currencyCode): int
    {
        if ($this->localRepository->canAccessTier('crm') || $this->crmApiClient === null) {
            return $this->localRepository->resolveCrmCurrencyId($currencyCode);
        }

        $resolved = $this->resolveRemoteCurrencyId(strtoupper(trim($currencyCode)));
        if ($resolved !== null) {
            return $resolved;
        }
        $fallback = $this->localRepository->resolveCrmCurrencyId($currencyCode);

        return $fallback > 0 ? $fallback : 1;
    }

    public function upsertCrmOrderHeader(array $headerData, ?int $existingCrmOrderId = null): int
    {
        if ($this->localRepository->canAccessTier('crm') || $this->crmApiClient === null) {
            return $this->localRepository->upsertCrmOrderHeader($headerData, $existingCrmOrderId);
        }

        if ($existingCrmOrderId !== null && $existingCrmOrderId > 0) {
            $res = $this->crmApiClient->put(self::ENDPOINT_CRM_ORDERS . "/{$existingCrmOrderId}", $headerData);
            return $res->isSuccess() ? $existingCrmOrderId : 0;
        }

        $res = $this->crmApiClient->post(self::ENDPOINT_CRM_ORDERS, $headerData);

        return $this->mapper->extractRecordId($res->data) ?? 0;
    }

    public function replaceCrmOrderInventoryItems(int $crmOrderId, array $inventoryRows): int
    {
        if ($this->localRepository->canAccessTier('crm') || $this->crmApiClient === null) {
            return $this->localRepository->replaceCrmOrderInventoryItems($crmOrderId, $inventoryRows);
        }

        $res = $this->crmApiClient->put(self::ENDPOINT_CRM_ORDERS . "/{$crmOrderId}", [
            'inventory_items' => $inventoryRows,
        ]);

        return $res->isSuccess() ? count($inventoryRows) : 0;
    }

    public function linkShopOrderToCrm(int $shopOrderId, int $crmOrderId): void
    {
        if ($this->localRepository->canAccessTier('shop') || $this->shopApiClient === null) {
            $this->localRepository->linkShopOrderToCrm($shopOrderId, $crmOrderId);
            return;
        }

        $this->shopApiClient->put(self::ENDPOINT_SHOP_ORDERS . "/{$shopOrderId}", [
            'crm_order_id' => $crmOrderId,
        ]);
    }

    public function updateShopOrderStatus(int $shopOrderId, string $newStatus, int $crmOrderId): bool
    {
        if ($this->localRepository->canAccessTier('shop') || $this->shopApiClient === null) {
            return $this->localRepository->updateShopOrderStatus($shopOrderId, $newStatus, $crmOrderId);
        }

        $res = $this->shopApiClient->put(self::ENDPOINT_SHOP_ORDERS . "/{$shopOrderId}", [
            'status'       => $newStatus,
            'crm_order_id' => $crmOrderId,
        ]);

        return $res->isSuccess();
    }

    public function findUnsyncedShopOrderIds(int $limit = 100): array
    {
        if ($this->localRepository->canAccessTier('shop') || $this->shopApiClient === null) {
            return $this->localRepository->findUnsyncedShopOrderIds($limit);
        }
        $res = $this->shopApiClient->get(self::ENDPOINT_SHOP_ORDERS, ['limit' => max(1, $limit)]);
        $ids = [];
        foreach ($res->isSuccess() ? $this->mapper->unwrapRecordList($res->data) : [] as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && empty($row['crm_order_id']) && (int) ($row['special_access'] ?? 1) === 1) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function findLinkedOrderPairsForReconciliation(int $limit = 200): array
    {
        if (
            ($this->localRepository->canAccessTier('shop') && $this->localRepository->canAccessTier('crm'))
            || $this->shopApiClient === null
            || $this->crmApiClient === null
        ) {
            return $this->localRepository->findLinkedOrderPairsForReconciliation($limit);
        }
        $shopRes = $this->shopApiClient->get(self::ENDPOINT_SHOP_ORDERS, ['limit' => max(1, $limit)]);
        $crmRes = $this->crmApiClient->get(self::ENDPOINT_CRM_ORDERS, ['limit' => max(1, $limit)]);
        if (!$shopRes->isSuccess() || !$crmRes->isSuccess()) {
            return [];
        }

        return $this->mapper->correlateRemoteOrderPairs(
            $this->mapper->unwrapRecordList($shopRes->data),
            $this->mapper->unwrapRecordList($crmRes->data)
        );
    }

    public function enqueueRetryJob(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        int $sourceRecordId,
        string $operation,
        string $errorMessage
    ): void {
        $this->localRepository->enqueueRetryJob(
            $sourceTier, $targetTier, $moduleName, $sourceRecordId, $operation, $errorMessage
        );
    }

    private function resolveRemoteCurrencyId(string $normalizedCode): ?int
    {
        if ($this->crmApiClient === null) {
            return null;
        }
        if ($normalizedCode !== '') {
            $res = $this->crmApiClient->get(self::ENDPOINT_CRM_CURRENCIES, ['search' => $normalizedCode]);
            $matched = $res->isSuccess()
                ? $this->mapper->findCurrencyIdByCode($this->mapper->unwrapRecordList($res->data), $normalizedCode)
                : null;
            if ($matched !== null) {
                return $matched;
            }
        }
        $baseRes = $this->crmApiClient->get(self::ENDPOINT_CRM_CURRENCIES, ['limit' => 100]);

        return $baseRes->isSuccess()
            ? $this->mapper->findBaseCurrencyId($this->mapper->unwrapRecordList($baseRes->data))
            : null;
    }
}
