<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\WorkflowNewsletterSyncRepositoryInterface;
use App\Core\Sync\Domain\Service\NewsletterCategoryMergeEngine;
use App\Core\Sync\Infrastructure\Client\NewsletterPeerHttpGateway;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Topology-aware decorator for WorkflowNewsletterSyncRepositoryInterface:
 * delegates to zero-overhead local SQL (`SqlWorkflowNewsletterSyncRepository`) when `crm` / `shop`
 * reside on the Panel database (`single-db`), and transparently bridges remote nodes via signed
 * System-Plane REST API (`/api/v1/{tier}/system/sync/newsletter`) in multi-server `standalone-node` clusters.
 *
 * Also distributes `newsletter.shared_signing_secret` and `newsletter.storefront_base_url` from Panel
 * to both `crm` and `shop` so stateless signed unsubscribe links generated in CRM verify cleanly on Shop.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class HttpWorkflowNewsletterSyncRepository implements WorkflowNewsletterSyncRepositoryInterface
{
    private const string ENDPOINT_SHOP_SYNC = '/api/v1/shop/system/sync/newsletter';
    private const string ENDPOINT_CRM_SYNC = '/api/v1/crm/system/sync/newsletter';
    private const string ENDPOINT_CRM_ENGINE = '/api/v1/crm/engine/newsletter';
    private const string ENDPOINT_SHOP_ENGINE = '/api/v1/shop/engine/shop_newsletter';

    private ?NewsletterPeerHttpGateway $crmGateway;
    private ?NewsletterPeerHttpGateway $shopGateway;
    private NewsletterCategoryMergeEngine $mergeEngine;

    public function __construct(
        private WorkflowNewsletterSyncRepositoryInterface $localRepository,
        ?TierRestApiClientInterface $crmApiClient = null,
        ?TierRestApiClientInterface $shopApiClient = null,
        private ?SqlNewsletterSystemSyncRepository $systemSyncRepo = null,
        ?NewsletterCategoryMergeEngine $mergeEngine = null,
    ) {
        $this->crmGateway = $crmApiClient !== null
            ? new NewsletterPeerHttpGateway($crmApiClient, self::ENDPOINT_CRM_SYNC, self::ENDPOINT_CRM_ENGINE)
            : null;
        $this->shopGateway = $shopApiClient !== null
            ? new NewsletterPeerHttpGateway($shopApiClient, self::ENDPOINT_SHOP_SYNC, self::ENDPOINT_SHOP_ENGINE)
            : null;
        $this->mergeEngine = $mergeEngine ?? new NewsletterCategoryMergeEngine();
    }

    public function canAccessTier(string $tier): bool
    {
        if ($this->localRepository->canAccessTier($tier)) {
            return true;
        }

        return match ($tier) {
            'crm'   => $this->crmGateway !== null,
            'shop'  => $this->shopGateway !== null,
            default => false,
        };
    }

    public function replicateCategoryPicklistToShop(): int
    {
        $config = $this->systemSyncRepo?->config();
        $secret = $config?->resolveOrInitPanelSigningSecret() ?? '';
        $storefrontUrl = $config?->resolvePanelStorefrontBaseUrl() ?? '';
        $this->syncSharedConfigToLocalTiers($secret, $storefrontUrl);

        if (!$this->localRepository->canAccessTier('crm') && $this->crmGateway !== null && $secret !== '') {
            $this->crmGateway->pushConfig([
                'shared_signing_secret' => $secret,
                'storefront_base_url'   => $storefrontUrl,
            ]);
        }

        if ($this->localRepository->canAccessTier('shop') || $this->shopGateway === null) {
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

    public function findShopSubscriptionById(int $shopSubId): ?array
    {
        if ($shopSubId <= 0) {
            return null;
        }

        return ($this->localRepository->canAccessTier('shop') || $this->shopGateway === null)
            ? $this->localRepository->findShopSubscriptionById($shopSubId)
            : $this->shopGateway->fetchById($shopSubId);
    }

    public function findShopSubscriptionByEmail(string $email): ?array
    {
        $clean = strtolower(trim($email));
        if ($clean === '') {
            return null;
        }

        return ($this->localRepository->canAccessTier('shop') || $this->shopGateway === null)
            ? $this->localRepository->findShopSubscriptionByEmail($clean)
            : $this->shopGateway->fetchByEmail($clean);
    }

    public function findCrmNewsletterById(int $crmRecordId): ?array
    {
        if ($crmRecordId <= 0) {
            return null;
        }

        return ($this->localRepository->canAccessTier('crm') || $this->crmGateway === null)
            ? $this->localRepository->findCrmNewsletterById($crmRecordId)
            : $this->crmGateway->fetchById($crmRecordId);
    }

    public function findCrmNewsletterByEmail(string $email): ?array
    {
        $clean = strtolower(trim($email));
        if ($clean === '') {
            return null;
        }

        return ($this->localRepository->canAccessTier('crm') || $this->crmGateway === null)
            ? $this->localRepository->findCrmNewsletterByEmail($clean)
            : $this->crmGateway->fetchByEmail($clean);
    }

    public function resolveCrmPartnerAndContactByEmail(string $email): ?array
    {
        $clean = strtolower(trim($email));
        if ($clean === '') {
            return null;
        }

        return ($this->localRepository->canAccessTier('crm') || $this->crmGateway === null)
            ? $this->localRepository->resolveCrmPartnerAndContactByEmail($clean)
            : $this->crmGateway->resolveCrmPartyByEmail($clean);
    }

    public function upsertCrmNewsletterRecord(array $payload, ?int $existingCrmId = null): int
    {
        return ($this->localRepository->canAccessTier('crm') || $this->crmGateway === null)
            ? $this->localRepository->upsertCrmNewsletterRecord($payload, $existingCrmId)
            : $this->crmGateway->upsertRecord($payload, $existingCrmId);
    }

    public function upsertShopSubscriptionRecord(array $payload, ?int $existingShopId = null): int
    {
        return ($this->localRepository->canAccessTier('shop') || $this->shopGateway === null)
            ? $this->localRepository->upsertShopSubscriptionRecord($payload, $existingShopId)
            : $this->shopGateway->upsertRecord($payload, $existingShopId);
    }

    public function findShopSubscriptionIdsForReconciliation(int $limit = 100): array
    {
        if ($this->localRepository->canAccessTier('shop') && $this->localRepository->canAccessTier('crm')) {
            return $this->localRepository->findShopSubscriptionIdsForReconciliation($limit);
        }
        if (!$this->canAccessTier('shop') || !$this->canAccessTier('crm')) {
            return [];
        }

        [$shopRows, $crmByEmail] = $this->loadReconciliationSnapshots($limit);
        $ids = [];
        foreach ($shopRows as $sRow) {
            $id = (int) ($sRow['id'] ?? 0);
            $email = strtolower(trim((string) ($sRow['email'] ?? '')));
            if ($id <= 0 || $email === '' || (int) ($sRow['special_access'] ?? 1) !== 1) {
                continue;
            }
            $cRow = $crmByEmail[$email] ?? null;
            if ($cRow === null || $this->hasRowDrift($sRow, $cRow)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function findCrmNewsletterIdsForReconciliation(int $limit = 100): array
    {
        if ($this->localRepository->canAccessTier('shop') && $this->localRepository->canAccessTier('crm')) {
            return $this->localRepository->findCrmNewsletterIdsForReconciliation($limit);
        }
        if (!$this->canAccessTier('shop') || !$this->canAccessTier('crm')) {
            return [];
        }

        [$shopRows, $crmByEmail] = $this->loadReconciliationSnapshots($limit);
        $shopByEmail = $this->indexRowsByEmail($shopRows);

        $ids = [];
        foreach ($crmByEmail as $email => $cRow) {
            $id = (int) ($cRow['id'] ?? 0);
            if ($id > 0 && $this->crmRowNeedsReconciliation($cRow, $shopByEmail[$email] ?? null)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function indexRowsByEmail(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $em = strtolower(trim((string) ($row['email'] ?? '')));
            if ($em !== '') {
                $indexed[$em] = $row;
            }
        }

        return $indexed;
    }

    /**
     * @param array<string, mixed>      $crmRow
     * @param array<string, mixed>|null $shopRow
     */
    private function crmRowNeedsReconciliation(array $crmRow, ?array $shopRow): bool
    {
        $crmActive = (int) ($crmRow['special_access'] ?? 1) === 1;
        if (!$crmActive) {
            return $shopRow !== null;
        }

        return $shopRow === null || $this->hasRowDrift($shopRow, $crmRow);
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
        foreach ([AppTier::crm(), AppTier::shop()] as $tier) {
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
        $shopRows = $this->fetchTierBatch('shop', $safeLimit);
        $crmRows = $this->fetchTierBatch('crm', $safeLimit);
        $crmByEmail = [];
        foreach ($crmRows as $row) {
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            if ($email !== '') {
                $crmByEmail[$email] = $row;
            }
        }

        return [$shopRows, $crmByEmail];
    }

    /** @return list<array<string, mixed>> */
    private function fetchTierBatch(string $tier, int $limit): array
    {
        if ($tier === 'shop') {
            return ($this->localRepository->canAccessTier('shop') && $this->systemSyncRepo !== null)
                ? $this->systemSyncRepo->listRecentTierSubscriptions(AppTier::shop(), $limit)
                : ($this->shopGateway?->fetchRecentBatch($limit) ?? []);
        }

        return ($this->localRepository->canAccessTier('crm') && $this->systemSyncRepo !== null)
            ? $this->systemSyncRepo->listRecentTierSubscriptions(AppTier::crm(), $limit)
            : ($this->crmGateway?->fetchRecentBatch($limit) ?? []);
    }

    /**
     * @param array<string, mixed> $shopRow
     * @param array<string, mixed> $crmRow
     */
    private function hasRowDrift(array $shopRow, array $crmRow): bool
    {
        if ((string) ($shopRow['status'] ?? '') !== (string) ($crmRow['newsletter_status'] ?? '')) {
            return true;
        }
        $shopStates = $this->mergeEngine->encodeStates(
            $this->mergeEngine->parseCategoryStates($shopRow['category_states_json'] ?? null)
        );
        $crmStates = $this->mergeEngine->encodeStates(
            $this->mergeEngine->parseCategoryStates($crmRow['category_states_json'] ?? null)
        );

        return $shopStates !== $crmStates;
    }
}
