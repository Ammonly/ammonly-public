<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Sync\Domain\Repository\CmsInquirySyncRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\CommercePeerHttpGateway;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Topology-aware decorator for CmsInquirySyncRepositoryInterface:
 * delegates to local SQL (`SqlCmsInquirySyncRepository`) in `single-db`, and bridges remote nodes
 * over signed System-Plane REST API (`/api/v1/system/sync/commerce`) on multi-server clusters.
 */
final class HttpCmsInquirySyncRepository implements CmsInquirySyncRepositoryInterface
{
    private readonly ?CommercePeerHttpGateway $crmGateway;
    private readonly ?CommercePeerHttpGateway $shopGateway;
    /** @var array<int, list<array<string, mixed>>> */
    private array $prefetchedShopMessages = [];
    /** @var array<int, list<array<string, mixed>>> */
    private array $prefetchedCrmPublicMessages = [];

    public function __construct(
        private readonly CmsInquirySyncRepositoryInterface $localRepository,
        ?TierApiClientInterface $crmApiClient = null,
        ?TierApiClientInterface $shopApiClient = null,
        private readonly ?SyncIdentityMapRepositoryInterface $identityMap = null,
    ) {
        $this->crmGateway = $crmApiClient !== null
            ? new CommercePeerHttpGateway($crmApiClient, AppTier::workspace())
            : null;
        $this->shopGateway = $shopApiClient !== null
            ? new CommercePeerHttpGateway($shopApiClient, AppTier::cms())
            : null;
    }

    public function canAccessShop(): bool
    {
        return $this->localRepository->canAccessShop() || $this->shopGateway !== null;
    }

    public function canAccessCrm(): bool
    {
        return $this->localRepository->canAccessCrm() || $this->crmGateway !== null;
    }

    public function findShopChatById(int $chatId): ?array
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->findShopChatById($chatId);
        }
        $res = $this->shopGateway->pull('inquiries', ['id' => $chatId]);
        if (!$res['ok'] || !is_array($res['data']['record'] ?? null)) {
            return null;
        }
        if (is_array($res['data']['messages'] ?? null)) {
            $this->prefetchedShopMessages[$chatId] = array_values(
                array_filter($res['data']['messages'], 'is_array')
            );
        }

        return $res['data']['record'];
    }

    public function fetchShopChatMessages(int $chatId): array
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->fetchShopChatMessages($chatId);
        }
        if (isset($this->prefetchedShopMessages[$chatId])) {
            $msgs = $this->prefetchedShopMessages[$chatId];
            unset($this->prefetchedShopMessages[$chatId]);

            return $msgs;
        }
        $res = $this->shopGateway->pull('inquiries', ['id' => $chatId]);

        return $res['ok'] && is_array($res['data']['messages'] ?? null)
            ? array_values(array_filter($res['data']['messages'], 'is_array'))
            : [];
    }

    public function findCrmInquiryById(int $inquiryId): ?array
    {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return $this->localRepository->findCrmInquiryById($inquiryId);
        }
        $res = $this->crmGateway->pull('inquiries', ['id' => $inquiryId]);
        if ($res['ok'] && is_array($res['data']['public_messages'] ?? null)) {
            $this->prefetchedCrmPublicMessages[$inquiryId] = array_values(
                array_filter($res['data']['public_messages'], 'is_array')
            );
        }

        return $res['ok'] && is_array($res['data']['record'] ?? null) ? $res['data']['record'] : null;
    }

    public function findCrmInquiryIdByShopId(int $shopChatId): ?int
    {
        return $this->identityMap?->resolveTargetId('cms', 'cms_inquiries', $shopChatId, 'workspace', 'inquiries')
            ?? $this->localRepository->findCrmInquiryIdByShopId($shopChatId);
    }

    public function findShopChatIdByCrmId(int $crmInquiryId): ?int
    {
        return $this->identityMap?->resolveTargetId('workspace', 'inquiries', $crmInquiryId, 'cms', 'cms_inquiries')
            ?? $this->localRepository->findShopChatIdByCrmId($crmInquiryId);
    }

    public function findCrmInquiryIdByMessageId(int $crmMessageId): ?int
    {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return $this->localRepository->findCrmInquiryIdByMessageId($crmMessageId);
        }
        $res = $this->crmGateway->pull('inquiries', ['message_id' => $crmMessageId]);
        $id = $res['ok'] ? (int) ($res['data']['inquiry_id'] ?? 0) : 0;

        return $id > 0 ? $id : null;
    }

    public function upsertCrmInquiryHeader(array $data, ?int $existingCrmId = null): int
    {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return $this->localRepository->upsertCrmInquiryHeader($data, $existingCrmId);
        }
        $res = $this->crmGateway->push('inquiries', 'upsert', [
            'record_id' => $existingCrmId,
            'record'    => $data,
        ]);

        return $res['ok'] ? (int) ($res['data']['record_id'] ?? ($existingCrmId ?? 0)) : 0;
    }

    public function updateShopChatHeader(int $shopChatId, array $data): int
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->updateShopChatHeader($shopChatId, $data);
        }
        if ($data === []) {
            return $shopChatId;
        }
        $res = $this->shopGateway->push('inquiries', 'upsert', [
            'record_id' => $shopChatId,
            'record'    => $data,
        ]);

        return $res['ok'] ? (int) ($res['data']['record_id'] ?? $shopChatId) : 0;
    }

    public function syncShopMessageToCrm(int $crmInquiryId, array $shopMsg): int
    {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return $this->localRepository->syncShopMessageToCrm($crmInquiryId, $shopMsg);
        }
        $res = $this->crmGateway->push('inquiries', 'upsert', [
            'record_id' => $crmInquiryId,
            'messages'  => [$shopMsg],
        ]);

        return $res['ok'] ? (int) ($res['data']['record_id'] ?? $crmInquiryId) : 0;
    }

    public function syncPublicCrmMessagesToShop(int $crmInquiryId, int $shopChatId): int
    {
        if ($this->localRepository->canAccessCrm() && $this->localRepository->canAccessShop()) {
            return $this->localRepository->syncPublicCrmMessagesToShop($crmInquiryId, $shopChatId);
        }
        $publicMessages = $this->prefetchedCrmPublicMessages[$crmInquiryId] ?? null;
        unset($this->prefetchedCrmPublicMessages[$crmInquiryId]);
        if ($publicMessages === null && $this->crmGateway !== null) {
            $pull = $this->crmGateway->pull('inquiries', ['id' => $crmInquiryId]);
            $publicMessages = $pull['ok'] && is_array($pull['data']['public_messages'] ?? null)
                ? array_values(array_filter($pull['data']['public_messages'], 'is_array'))
                : [];
        }
        if (($publicMessages ?? []) === [] || $this->shopGateway === null) {
            return 0;
        }
        $push = $this->shopGateway->push('inquiries', 'upsert', [
            'record_id' => $shopChatId,
            'messages'  => $publicMessages,
        ]);

        return $push['ok'] ? (int) ($push['data']['replicated_messages'] ?? 0) : 0;
    }

    public function findUnsyncedShopChatIds(int $limit = 50): array
    {
        if ($this->localRepository->canAccessShop() || $this->shopGateway === null) {
            return $this->localRepository->findUnsyncedShopChatIds($limit);
        }
        $res = $this->shopGateway->pull('inquiries', ['limit' => max(1, $limit)]);
        $ids = $res['ok'] && is_array($res['data']['ids'] ?? null)
            ? array_values(array_filter(array_map('intval', $res['data']['ids']), static fn(int $i): bool => $i > 0))
            : [];
        if ($this->identityMap === null) {
            return $ids;
        }

        return array_values(array_filter(
            $ids,
            fn(int $id): bool => $this->identityMap->resolveTargetId(
                'cms', 'cms_inquiries', $id, 'workspace', 'inquiries'
            ) === null
        ));
    }

    public function findLinkedCrmInquiryIds(int $limit = 50): array
    {
        if ($this->identityMap instanceof SqlSyncIdentityMapRepository) {
            return $this->identityMap->findLinkedTargetIds('cms', 'cms_inquiries', 'workspace', 'inquiries', $limit);
        }

        return $this->localRepository->findLinkedCrmInquiryIds($limit);
    }

    public function resolveRemoteCrmParty(array $shopChat, string $firstName, string $lastName): ?array
    {
        if ($this->localRepository->canAccessCrm() || $this->crmGateway === null) {
            return null;
        }

        return $this->crmGateway->resolveWorkspaceParty([
            'first_name' => $firstName,
            'last_name'  => $lastName,
            'email'      => (string) ($shopChat['customer_email'] ?? ''),
            'phone'      => (string) ($shopChat['customer_phone'] ?? ''),
        ]);
    }

    public function resolveRemoteCrmProductId(?int $shopProductId, ?string $productSku = null): ?int
    {
        $mapped = ($shopProductId !== null && $shopProductId > 0)
            ? $this->identityMap?->resolveTargetId('cms', 'cms_products', $shopProductId, 'workspace', 'products')
            : null;
        if ($mapped !== null) {
            return $mapped;
        }
        $sku = trim((string) ($productSku ?? ''));
        $canLookup = $shopProductId !== null && $shopProductId > 0
            && $sku !== '' && !$this->localRepository->canAccessCrm() && $this->crmGateway !== null;
        $map = $canLookup
            ? $this->crmGateway->resolveWorkspaceSkus([['item_type' => 'product', 'sku' => $sku]])
            : [];

        return $map['products:' . $sku] ?? null;
    }
}
