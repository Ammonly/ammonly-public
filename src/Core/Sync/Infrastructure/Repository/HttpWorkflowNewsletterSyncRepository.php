<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Sync\Domain\Repository\WorkflowNewsletterSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\NewsletterPeerHttpGateway;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Topology-aware decorator for WorkflowNewsletterSyncRepositoryInterface:
 * delegates to local SQL (`SqlWorkflowNewsletterSyncRepository`) in `single-db`, and bridges remote nodes
 * via signed System-Plane REST API (`/api/v1/system/sync/newsletter`) in `standalone-node` clusters.
 */
final readonly class HttpWorkflowNewsletterSyncRepository implements WorkflowNewsletterSyncRepositoryInterface
{
    private const string ENDPOINT_SYSTEM_SYNC = NewsletterPeerHttpGateway::CANONICAL_SYNC_ENDPOINT;
    private const string ENDPOINT_CRM_ENGINE = '/api/v1/workspace/engine/forms';
    private const string ENDPOINT_SHOP_ENGINE = '/api/v1/cms/engine/cms_forms';

    private ?NewsletterPeerHttpGateway $crmGateway;
    private ?NewsletterPeerHttpGateway $shopGateway;

    public function __construct(
        private WorkflowNewsletterSyncRepositoryInterface $localRepository,
        TierRestApiClientInterface|TierApiClientInterface|null $crmApiClient = null,
        TierRestApiClientInterface|TierApiClientInterface|null $shopApiClient = null,
        private ?SqlNewsletterSystemSyncRepository $systemSyncRepo = null,
    ) {
        $this->crmGateway = $crmApiClient !== null
            ? new NewsletterPeerHttpGateway(
                $crmApiClient,
                self::ENDPOINT_SYSTEM_SYNC,
                self::ENDPOINT_CRM_ENGINE,
                AppTier::workspace()
            )
            : null;
        $this->shopGateway = $shopApiClient !== null
            ? new NewsletterPeerHttpGateway(
                $shopApiClient,
                self::ENDPOINT_SYSTEM_SYNC,
                self::ENDPOINT_SHOP_ENGINE,
                AppTier::cms()
            )
            : null;
    }

    public function consumeLastError(): ?string
    {
        $crmErr = $this->crmGateway?->consumeLastError();
        $shopErr = $this->shopGateway?->consumeLastError();
        $parts = array_values(array_filter([
            $shopErr !== null ? 'shop(' . $shopErr . ')' : null,
            $crmErr !== null ? 'crm(' . $crmErr . ')' : null,
        ]));

        return $parts !== [] ? implode('; ', $parts) : null;
    }

    public function canAccessTier(string $tier): bool
    {
        if ($this->localRepository->canAccessTier($tier)) {
            return true;
        }

        return match ($tier) {
            'workspace', 'crm' => $this->crmGateway !== null,
            'cms', 'shop'      => $this->shopGateway !== null,
            default            => false,
        };
    }

    public function replicateCategoryPicklistToShop(): int
    {
        $config = $this->systemSyncRepo?->config();
        $secret = $config?->resolveOrInitPanelSigningSecret() ?? '';
        $storefrontUrl = $config?->resolvePanelStorefrontBaseUrl() ?? '';
        $this->syncSharedConfigToLocalTiers($secret, $storefrontUrl);

        if (!$this->localRepository->canAccessTier('workspace') && $this->crmGateway !== null && $secret !== '') {
            $this->crmGateway->pushConfig([
                'shared_signing_secret' => $secret,
                'storefront_base_url'   => $storefrontUrl,
            ]);
        }

        if ($this->localRepository->canAccessTier('cms') || $this->shopGateway === null) {
            return $this->localRepository->replicateCategoryPicklistToShop();
        }

        $snap = $config?->readPanelPicklistSnapshot() ?? ['header' => null, 'values' => []];
        if ($snap['values'] === [] && $secret === '' && $storefrontUrl === '') {
            return 0;
        }
        $data = $this->shopGateway->pushConfig([
            'picklist_header'       => $snap['header'],
            'picklist_values'       => $snap['values'],
            'shared_signing_secret' => $secret,
            'storefront_base_url'   => $storefrontUrl,
        ]);

        return $data !== [] ? (int) ($data['dictionary_values'] ?? count($snap['values'])) : 0;
    }

    public function findShopEventById(int $shopEventId): ?array
    {
        if ($shopEventId <= 0) {
            return null;
        }

        return ($this->localRepository->canAccessTier('cms') || $this->shopGateway === null)
            ? $this->localRepository->findShopEventById($shopEventId)
            : $this->shopGateway->fetchById($shopEventId);
    }

    public function findShopEventByUuid(string $eventUuid): ?array
    {
        $clean = trim($eventUuid);
        if ($clean === '') {
            return null;
        }

        return ($this->localRepository->canAccessTier('cms') || $this->shopGateway === null)
            ? $this->localRepository->findShopEventByUuid($clean)
            : $this->shopGateway->fetchByEventUuid($clean);
    }

    public function findCrmEventById(int $crmEventId): ?array
    {
        if ($crmEventId <= 0) {
            return null;
        }

        return ($this->localRepository->canAccessTier('workspace') || $this->crmGateway === null)
            ? $this->localRepository->findCrmEventById($crmEventId)
            : $this->crmGateway->fetchById($crmEventId);
    }

    public function findCrmEventByUuid(string $eventUuid): ?array
    {
        $clean = trim($eventUuid);
        if ($clean === '') {
            return null;
        }

        return ($this->localRepository->canAccessTier('workspace') || $this->crmGateway === null)
            ? $this->localRepository->findCrmEventByUuid($clean)
            : $this->crmGateway->fetchByEventUuid($clean);
    }

    public function upsertCrmEvent(array $payload, ?int $existingCrmId = null): int
    {
        return ($this->localRepository->canAccessTier('workspace') || $this->crmGateway === null)
            ? $this->localRepository->upsertCrmEvent($payload, $existingCrmId)
            : $this->crmGateway->upsertRecord($payload, $existingCrmId);
    }

    public function upsertShopEvent(array $payload, ?int $existingShopId = null): int
    {
        return ($this->localRepository->canAccessTier('cms') || $this->shopGateway === null)
            ? $this->localRepository->upsertShopEvent($payload, $existingShopId)
            : $this->shopGateway->upsertRecord($payload, $existingShopId);
    }

    public function findShopSubscriptionIdsForReconciliation(int $limit = 100): array
    {
        if ($this->localRepository->canAccessTier('cms') && $this->localRepository->canAccessTier('workspace')) {
            return $this->localRepository->findShopSubscriptionIdsForReconciliation($limit);
        }
        if (!$this->canAccessTier('cms') || !$this->canAccessTier('workspace')) {
            return [];
        }

        [$shopRows, $crmByUuid] = $this->loadReconciliationSnapshots($limit);
        $ids = [];
        foreach ($shopRows as $sRow) {
            $id = (int) ($sRow['id'] ?? 0);
            $uuid = trim((string) ($sRow['event_uuid'] ?? ''));
            $status = strtolower(trim((string) ($sRow['newsletter_status'] ?? '')));
            $isEligible = $id > 0 && $uuid !== '' && $status !== 'error' && (int) ($sRow['special_access'] ?? 1) === 1;
            if ($isEligible && !isset($crmByUuid[$uuid])) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function findCrmNewsletterIdsForReconciliation(int $limit = 100): array
    {
        if ($this->localRepository->canAccessTier('cms') && $this->localRepository->canAccessTier('workspace')) {
            return $this->localRepository->findCrmNewsletterIdsForReconciliation($limit);
        }
        if (!$this->canAccessTier('cms') || !$this->canAccessTier('workspace')) {
            return [];
        }

        [$shopRows, $crmByUuid] = $this->loadReconciliationSnapshots($limit);
        $shopByUuid = $this->indexRowsByEventUuid($shopRows);
        $ids = [];
        foreach ($crmByUuid as $uuid => $cRow) {
            if ($this->crmRowNeedsShopReconciliation($cRow, $shopByUuid[$uuid] ?? null)) {
                $ids[] = (int) $cRow['id'];
            }
        }

        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function indexRowsByEventUuid(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $uuid = trim((string) ($row['event_uuid'] ?? ''));
            if ($uuid !== '') {
                $indexed[$uuid] = $row;
            }
        }

        return $indexed;
    }

    /**
     * @param array<string, mixed>      $crmRow
     * @param array<string, mixed>|null $shopRow
     */
    private function crmRowNeedsShopReconciliation(array $crmRow, ?array $shopRow): bool
    {
        $id = (int) ($crmRow['id'] ?? 0);
        $status = strtolower(trim((string) ($crmRow['newsletter_status'] ?? '')));
        if ($id <= 0 || $status === 'error') {
            return false;
        }
        $crmActive = (int) ($crmRow['special_access'] ?? 1) === 1;
        $shopActive = $shopRow !== null && (int) ($shopRow['special_access'] ?? 1) === 1;

        return ($crmActive && $shopRow === null) || (!$crmActive && $shopActive);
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
            $sourceTier,
            $targetTier,
            $moduleName,
            $sourceRecordId,
            $operation,
            $errorMessage
        );
    }

    private function syncSharedConfigToLocalTiers(string $secret, string $storefrontUrl): void
    {
        $config = $this->systemSyncRepo?->config();
        if ($config === null) {
            return;
        }
        foreach ([AppTier::workspace(), AppTier::cms()] as $tier) {
            if (!$this->localRepository->canAccessTier($tier->value)) {
                continue;
            }
            if ($secret !== '') {
                $config->persistEncryptedSetting(
                    $tier,
                    SqlNewsletterSharedConfigRepository::SETTING_SIGNING_SECRET,
                    $secret,
                    'Shared HMAC signing secret for cross-tier CRM <-> Shop newsletter unsubscribe links'
                );
            }
            if ($storefrontUrl !== '') {
                $config->persistPlainSetting(
                    $tier,
                    SqlNewsletterSharedConfigRepository::SETTING_STOREFRONT_URL,
                    $storefrontUrl,
                    'Canonical storefront HTTPS base URL for CRM newsletter unsubscribe links'
                );
            }
        }
    }

    /** @return array{0: list<array<string, mixed>>, 1: array<string, array<string, mixed>>} */
    private function loadReconciliationSnapshots(int $limit): array
    {
        $safeLimit = max(1, min(250, $limit));
        $shopRows = $this->fetchTierBatch('cms', $safeLimit);
        $crmRows = $this->fetchTierBatch('workspace', $safeLimit);
        $crmByUuid = [];
        foreach ($crmRows as $row) {
            $uuid = trim((string) ($row['event_uuid'] ?? ''));
            if ($uuid !== '') {
                $crmByUuid[$uuid] = $row;
            }
        }

        return [$shopRows, $crmByUuid];
    }

    /** @return list<array<string, mixed>> */
    private function fetchTierBatch(string $tier, int $limit): array
    {
        if ($tier === 'cms') {
            return ($this->localRepository->canAccessTier('cms') && $this->systemSyncRepo !== null)
                ? $this->systemSyncRepo->listRecentTierSubscriptions(AppTier::cms(), $limit)
                : ($this->shopGateway?->fetchRecentBatch($limit) ?? []);
        }

        return ($this->localRepository->canAccessTier('workspace') && $this->systemSyncRepo !== null)
            ? $this->systemSyncRepo->listRecentTierSubscriptions(AppTier::workspace(), $limit)
            : ($this->crmGateway?->fetchRecentBatch($limit) ?? []);
    }
}
