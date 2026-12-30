<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;
use App\Core\Sync\Domain\Repository\CmsOrderSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\CommerceOrderPeerAdapter;
use App\Core\Sync\Infrastructure\Client\CommercePeerHttpGateway;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;
use App\Core\Sync\Infrastructure\Client\WorkspaceIdentityRemoteClient;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Topology-aware decorator for CmsOrderSyncRepositoryInterface:
 * uses local SQL when both `workspace` and `cms` reside on the current database,
 * prefers signed System-Plane `/api/v1/system/sync/commerce` (`TierApiClientInterface`) across cluster hosts,
 * and retains `TierRestApiClientInterface` support for legacy REST callers.
 */
final readonly class HttpCmsOrderSyncRepository implements CmsOrderSyncRepositoryInterface
{
    private const string ENDPOINT_CRM_ORDERS = '/api/v1/workspace/engine/orders';
    private const string ENDPOINT_CRM_CURRENCIES = '/api/v1/workspace/engine/currencies';
    private const string ENDPOINT_SHOP_ORDERS = '/api/v1/cms/engine/cms_orders';

    private ?TierRestApiClientInterface $crmApiClient;
    private ?TierRestApiClientInterface $shopApiClient;
    private bool $hasCrmSystem;
    private bool $hasShopSystem;
    private CommerceOrderPeerAdapter $peerAdapter;
    private ?WorkspaceIdentityRemoteClient $remoteIdentity;
    private HttpCmsOrderResponseMapper $mapper;

    public function __construct(
        private CmsOrderSyncRepositoryInterface $localRepository,
        TierRestApiClientInterface|TierApiClientInterface|null $crmApiClient = null,
        TierRestApiClientInterface|TierApiClientInterface|null $shopApiClient = null,
        ?WorkspaceIdentityRemoteClient $remoteIdentity = null,
        ?HttpCmsOrderResponseMapper $mapper = null,
    ) {
        $this->crmApiClient = $crmApiClient instanceof TierRestApiClientInterface ? $crmApiClient : null;
        $this->shopApiClient = $shopApiClient instanceof TierRestApiClientInterface ? $shopApiClient : null;
        $crmSys = $crmApiClient instanceof TierApiClientInterface
            ? new CommercePeerHttpGateway($crmApiClient, AppTier::workspace())
            : null;
        $shopSys = $shopApiClient instanceof TierApiClientInterface
            ? new CommercePeerHttpGateway($shopApiClient, AppTier::cms())
            : null;
        $this->hasCrmSystem = $crmSys !== null;
        $this->hasShopSystem = $shopSys !== null;
        $this->mapper = $mapper ?? new HttpCmsOrderResponseMapper();
        $this->peerAdapter = new CommerceOrderPeerAdapter($crmSys, $shopSys, $this->mapper);
        $this->remoteIdentity = $remoteIdentity
            ?? ($this->crmApiClient !== null ? new WorkspaceIdentityRemoteClient($this->crmApiClient) : null);
    }

    public function hasOrderTables(): bool
    {
        return $this->canAccessTier('workspace') && $this->canAccessTier('cms');
    }

    public function canAccessTier(string $tier): bool
    {
        if ($this->localRepository->canAccessTier($tier)) {
            return true;
        }

        return match ($tier) {
            'workspace', 'crm' => $this->hasCrmSystem || $this->crmApiClient !== null,
            'cms', 'shop'      => $this->hasShopSystem || $this->shopApiClient !== null,
            default            => false,
        };
    }

    public function resolveOrCreateCrmCompany(string $name, string $vatId, array $cleanData): ?int
    {
        if ($this->localRepository->canAccessTier('workspace')) {
            return $this->localRepository->resolveOrCreateCrmCompany($name, $vatId, $cleanData);
        }

        return $this->hasCrmSystem
            ? $this->peerAdapter->resolveCompany($name, $vatId, $cleanData)
            : $this->remoteIdentity?->resolveOrCreateCompany(
                $name,
                $vatId,
                WorkspaceIdentityResolverService::normalizeVat($vatId),
                1,
                WorkspaceIdentityResolverService::stripSensitiveKeys($cleanData)
            );
    }

    public function resolveOrCreateCrmContact(
        string $first,
        string $last,
        string $email,
        ?string $phone,
        ?int $crmCompanyId,
        array $cleanData,
    ): ?int {
        if ($this->localRepository->canAccessTier('workspace')) {
            return $this->localRepository->resolveOrCreateCrmContact(
                $first, $last, $email, $phone, $crmCompanyId, $cleanData
            );
        }

        return $this->hasCrmSystem
            ? $this->peerAdapter->resolveContact($first, $last, $email, $phone)
            : $this->remoteIdentity?->resolveOrCreateContact(
                $first,
                $last,
                WorkspaceIdentityResolverService::normalizeEmail($email),
                $phone,
                $crmCompanyId,
                1,
                WorkspaceIdentityResolverService::stripSensitiveKeys($cleanData)
            );
    }

    public function findShopOrderWithLinks(int $shopOrderId): ?array
    {
        if ($this->localRepository->canAccessTier('cms')) {
            $local = $this->localRepository->findShopOrderWithLinks($shopOrderId);

            return $local !== null ? $this->peerAdapter->enrichWorkspaceCustomerLinks($local) : null;
        }
        if ($this->hasShopSystem) {
            return $this->peerAdapter->fetchShopOrder($shopOrderId);
        }

        return ($this->shopApiClient !== null && ($res = $this->shopApiClient->get(
            self::ENDPOINT_SHOP_ORDERS . "/{$shopOrderId}"
        ))->isSuccess()) ? $this->mapper->unwrapRecord($res->data) : null;
    }

    public function findShopOrderItemsWithCrmLinks(int $shopOrderId): array
    {
        $crmIsLocal = $this->localRepository->canAccessTier('workspace');
        if ($this->localRepository->canAccessTier('cms')) {
            $localItems = $this->localRepository->findShopOrderItemsWithCrmLinks($shopOrderId);

            return $crmIsLocal ? $localItems : $this->peerAdapter->enrichItemsWithRemoteWorkspaceSkus($localItems);
        }
        if ($this->hasShopSystem) {
            return $this->peerAdapter->fetchShopOrderItems($shopOrderId, $crmIsLocal);
        }

        return ($this->shopApiClient !== null && ($res = $this->shopApiClient->get(
            '/api/v1/cms/engine/cms_order_items',
            ['order_id' => $shopOrderId]
        ))->isSuccess()) ? $this->mapper->unwrapRecordList($res->data) : [];
    }

    public function findCrmOrderById(int $crmOrderId): ?array
    {
        if ($this->localRepository->canAccessTier('workspace')) {
            return $this->localRepository->findCrmOrderById($crmOrderId);
        }
        if ($this->hasCrmSystem) {
            return $this->peerAdapter->fetchCrmOrderById($crmOrderId);
        }

        return ($this->crmApiClient !== null && ($res = $this->crmApiClient->get(
            self::ENDPOINT_CRM_ORDERS . "/{$crmOrderId}"
        ))->isSuccess()) ? $this->mapper->unwrapRecord($res->data) : null;
    }

    public function findCrmOrderIdByNumber(string $orderNumber): ?int
    {
        $normNumber = trim($orderNumber);
        if ($this->localRepository->canAccessTier('workspace') || $normNumber === '') {
            return $normNumber === '' ? null : $this->localRepository->findCrmOrderIdByNumber($orderNumber);
        }
        if ($this->hasCrmSystem) {
            return $this->peerAdapter->findCrmOrderIdByNumber($normNumber);
        }

        return $this->crmApiClient !== null
            ? $this->mapper->findExactRemoteRecordId(
                $this->crmApiClient,
                self::ENDPOINT_CRM_ORDERS,
                ['search' => $normNumber],
                static fn(array $row): bool => trim((string) ($row['order_number'] ?? '')) === $normNumber
            )
            : null;
    }

    public function findShopOrderForCrmOrder(int $crmOrderId, string $orderNumber, ?int $mappedShopId = null): ?array
    {
        if ($this->localRepository->canAccessTier('cms')) {
            return $this->localRepository->findShopOrderForCrmOrder($crmOrderId, $orderNumber, $mappedShopId);
        }
        $byId = ($mappedShopId !== null && $mappedShopId > 0) ? $this->findShopOrderWithLinks($mappedShopId) : null;
        $normNumber = trim($orderNumber);
        if ($byId !== null || $normNumber === '') {
            return $byId;
        }

        return $this->hasShopSystem
            ? $this->peerAdapter->fetchShopOrderByNumber($normNumber)
            : $this->searchLegacyShopOrderByNumber($normNumber);
    }

    public function resolveCrmCurrencyId(string $currencyCode): int
    {
        if ($this->localRepository->canAccessTier('workspace')) {
            return $this->localRepository->resolveCrmCurrencyId($currencyCode);
        }
        if ($this->hasCrmSystem) {
            return $this->peerAdapter->resolveCurrencyId($currencyCode);
        }
        $resolved = $this->resolveRemoteCurrencyId(strtoupper(trim($currencyCode)));

        return $resolved ?? max(1, $this->localRepository->resolveCrmCurrencyId($currencyCode));
    }

    public function upsertCrmOrderHeader(array $headerData, ?int $existingCrmOrderId = null): int
    {
        if ($this->localRepository->canAccessTier('workspace')) {
            return $this->localRepository->upsertCrmOrderHeader($headerData, $existingCrmOrderId);
        }
        if ($this->hasCrmSystem) {
            return $this->peerAdapter->upsertCrmHeader($headerData, $existingCrmOrderId);
        }

        return $this->upsertLegacyRestCrmHeader($headerData, $existingCrmOrderId);
    }

    public function replaceWorkspaceOrderLineItems(int $workspaceOrderId, array $lineItemRows): int
    {
        if ($this->localRepository->canAccessTier('workspace')) {
            return $this->localRepository->replaceWorkspaceOrderLineItems($workspaceOrderId, $lineItemRows);
        }
        if ($this->hasCrmSystem) {
            return $this->peerAdapter->replaceCrmLineItems($workspaceOrderId, $lineItemRows);
        }

        return ($this->crmApiClient !== null && $this->crmApiClient->put(
            self::ENDPOINT_CRM_ORDERS . "/{$workspaceOrderId}",
            ['line_items' => $lineItemRows]
        )->isSuccess()) ? count($lineItemRows) : 0;
    }

    public function linkShopOrderToCrm(int $shopOrderId, int $crmOrderId): void
    {
        if ($this->localRepository->canAccessTier('cms')) {
            $this->localRepository->linkShopOrderToCrm($shopOrderId, $crmOrderId);
        }
    }

    public function updateShopOrderStatus(int $shopOrderId, string $newStatus, int $crmOrderId): bool
    {
        if ($this->localRepository->canAccessTier('cms')) {
            return $this->localRepository->updateShopOrderStatus($shopOrderId, $newStatus, $crmOrderId);
        }
        if ($this->hasShopSystem) {
            return $this->peerAdapter->updateShopStatus($shopOrderId, $newStatus, $crmOrderId);
        }

        return $this->shopApiClient !== null
            && $this->shopApiClient->put(
                self::ENDPOINT_SHOP_ORDERS . "/{$shopOrderId}",
                ['status' => $newStatus]
            )->isSuccess();
    }

    public function findUnsyncedShopOrderIds(int $limit = 100): array
    {
        if ($this->localRepository->canAccessTier('cms')) {
            return $this->localRepository->findUnsyncedShopOrderIds($limit);
        }
        if ($this->hasShopSystem) {
            return $this->peerAdapter->findUnsyncedShopOrderIds($limit);
        }
        $res = $this->shopApiClient?->get(self::ENDPOINT_SHOP_ORDERS, ['limit' => max(1, $limit)]);
        $ids = [];
        foreach (($res !== null && $res->isSuccess()) ? $this->mapper->unwrapRecordList($res->data) : [] as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && (int) ($row['special_access'] ?? 1) === 1) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function findLinkedOrderPairsForReconciliation(int $limit = 200): array
    {
        $bothLocal = $this->localRepository->canAccessTier('cms')
            && $this->localRepository->canAccessTier('workspace');
        $missingShop = !$this->hasShopSystem && $this->shopApiClient === null;
        $missingCrm = !$this->hasCrmSystem && $this->crmApiClient === null;
        if ($bothLocal || $missingShop || $missingCrm) {
            return $this->localRepository->findLinkedOrderPairsForReconciliation($limit);
        }
        if ($this->hasShopSystem && $this->hasCrmSystem) {
            return $this->peerAdapter->findLinkedOrderPairs($limit);
        }
        $shopRes = $this->shopApiClient?->get(self::ENDPOINT_SHOP_ORDERS, ['limit' => max(1, $limit)]);
        $crmRes = $this->crmApiClient?->get(self::ENDPOINT_CRM_ORDERS, ['limit' => max(1, $limit)]);

        return ($shopRes !== null && $crmRes !== null && $shopRes->isSuccess() && $crmRes->isSuccess())
            ? $this->mapper->correlateRemoteOrderPairs(
                $this->mapper->unwrapRecordList($shopRes->data),
                $this->mapper->unwrapRecordList($crmRes->data)
            )
            : [];
    }

    public function enqueueRetryJob(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        int $sourceRecordId,
        string $operation,
        string $errorMessage,
    ): void {
        $this->localRepository->enqueueRetryJob(
            $sourceTier, $targetTier, $moduleName, $sourceRecordId, $operation, $errorMessage
        );
    }

    /** @return array<string, mixed>|null */
    private function searchLegacyShopOrderByNumber(string $normNumber): ?array
    {
        $res = $this->shopApiClient?->get(self::ENDPOINT_SHOP_ORDERS, ['search' => $normNumber]);
        foreach (($res !== null && $res->isSuccess()) ? $this->mapper->unwrapRecordList($res->data) : [] as $row) {
            if (trim((string) ($row['order_number'] ?? '')) === $normNumber) {
                return $row;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $headerData */
    private function upsertLegacyRestCrmHeader(array $headerData, ?int $existingCrmOrderId): int
    {
        if ($this->crmApiClient === null) {
            return 0;
        }
        if ($existingCrmOrderId !== null && $existingCrmOrderId > 0) {
            $res = $this->crmApiClient->put(self::ENDPOINT_CRM_ORDERS . "/{$existingCrmOrderId}", $headerData);

            return $res->isSuccess() ? $existingCrmOrderId : 0;
        }

        return $this->mapper->extractRecordId($this->crmApiClient->post(self::ENDPOINT_CRM_ORDERS, $headerData)->data)
            ?? 0;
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
