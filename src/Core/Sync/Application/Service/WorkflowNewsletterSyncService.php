<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Repository\WorkflowNewsletterSyncRepositoryInterface;
use App\Core\Sync\Domain\Service\NewsletterCrossTierPayloadBuilder;
use App\Core\Sync\Infrastructure\Client\ClusterSyncPeerClientFactory;
use App\Core\Sync\Infrastructure\Repository\HttpWorkflowNewsletterSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlNewsletterSystemSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Sync\Infrastructure\Repository\SqlWorkflowNewsletterSyncRepository;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use PDOException;

/**
 * Panel Control Plane orchestrator for bidirectional, multi-category Newsletter synchronization
 * (`Shop[1..N]` `s_mod_newsletter_subscriptions` <-> Panel `Workflow #3` <-> `CRM` `c_mod_newsletter_records`).
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class WorkflowNewsletterSyncService
{
    private const int SHOP_SYNC_PROFILE_ID = 2;

    public function __construct(
        private WorkflowNewsletterSyncRepositoryInterface $repository,
        private ?SyncIdentityMapRepositoryInterface $identityMap = null,
        private ?SyncAuditRepositoryInterface $auditRepository = null,
        private NewsletterCrossTierPayloadBuilder $payloadBuilder = new NewsletterCrossTierPayloadBuilder()
    ) {
    }

    public static function createFromPdo(PDO $pdo): self
    {
        $peerFactory = new ClusterSyncPeerClientFactory();
        $repo = new HttpWorkflowNewsletterSyncRepository(
            SqlWorkflowNewsletterSyncRepository::fromPanelEnvironment($pdo),
            $peerFactory->createOptionalForTier(AppTier::crm()),
            $peerFactory->createOptionalForTier(AppTier::shop()),
            new SqlNewsletterSystemSyncRepository($pdo)
        );

        return new self(
            $repo,
            new SqlSyncIdentityMapRepository($pdo),
            new SqlSyncAuditRepository($pdo),
            new NewsletterCrossTierPayloadBuilder()
        );
    }

    public function syncDictionaryToShop(): int
    {
        try {
            return $this->repository->replicateCategoryPicklistToShop();
        } catch (Exception $e) {
            error_log('[WorkflowNewsletterSyncService] Dictionary sync skipped: ' . $e->getMessage());
            return 0;
        }
    }

    public function syncShopSubscriptionToCrm(int $shopSubId): ?int
    {
        if (
            $shopSubId <= 0
            || SyncExecutionContext::isSuppressed('shop_newsletter', $shopSubId)
            || !$this->repository->canAccessTier('crm')
        ) {
            return null;
        }

        $shopRow = $this->repository->findShopSubscriptionById($shopSubId);

        return $shopRow !== null ? $this->persistShopRowToCrm($shopSubId, $shopRow) : null;
    }

    public function syncCrmRecordToShop(int $crmRecordId, ?string $operation = null): bool
    {
        if (
            $crmRecordId <= 0
            || SyncExecutionContext::isSuppressed('newsletter', $crmRecordId)
            || !$this->repository->canAccessTier('shop')
        ) {
            return false;
        }

        return $this->persistCrmMutationToShop($crmRecordId, $operation ?? 'update');
    }

    /**
     * @return array{dictionary_values: int, shop_to_crm: int, crm_to_shop: int}
     */
    public function reconcileNewsletterBatch(int $limit = 100): array
    {
        $dictionaryValues = $this->syncDictionaryToShop();
        $shopToCrm = 0;
        foreach ($this->repository->findShopSubscriptionIdsForReconciliation($limit) as $shopSubId) {
            if ($this->syncShopSubscriptionToCrm($shopSubId) !== null) {
                $shopToCrm++;
            }
        }

        $crmToShop = 0;
        foreach ($this->repository->findCrmNewsletterIdsForReconciliation($limit) as $crmId) {
            if ($this->syncCrmRecordToShop($crmId, 'update')) {
                $crmToShop++;
            }
        }

        return [
            'dictionary_values' => $dictionaryValues,
            'shop_to_crm'       => $shopToCrm,
            'crm_to_shop'       => $crmToShop,
        ];
    }

    /** @param array<string, mixed> $shopRow */
    private function persistShopRowToCrm(int $shopSubId, array $shopRow): ?int
    {
        $email = strtolower(trim((string) ($shopRow['email'] ?? '')));
        if ($email === '') {
            return null;
        }

        $started = (int) round(microtime(true) * 1000);
        SyncExecutionContext::enter('shop_newsletter', $shopSubId);

        try {
            $existingCrm = $this->repository->findCrmNewsletterByEmail($email);
            $existingCrmId = $existingCrm !== null ? (int) $existingCrm['id'] : null;
            $needsLookup = empty($existingCrm['contact_id']) || empty($existingCrm['related_party_ref']);
            $match = $needsLookup ? $this->repository->resolveCrmPartnerAndContactByEmail($email) : null;
            $built = $this->payloadBuilder->buildCrmPayloadFromShop($email, $shopRow, $existingCrm, $match);

            $crmId = $this->upsertCrmSuppressed($built['payload'], $existingCrmId);
            if ($crmId > 0) {
                $delta = $this->payloadBuilder->buildBackpropagatedShopDelta(
                    $shopRow,
                    $built['merged_states'],
                    $built['merged_active']
                );
                if ($delta !== null) {
                    $this->repository->upsertShopSubscriptionRecord($delta, $shopSubId);
                }
                $this->finalizeSyncTrace(
                    $shopSubId,
                    $crmId,
                    'shop_to_crm',
                    $existingCrmId !== null ? 'PUT' : 'POST',
                    $started,
                    ['email' => $email, 'status' => $built['status'], 'categories' => $built['merged_active']]
                );
            }

            return $crmId > 0 ? $crmId : null;
        } catch (Exception $e) {
            error_log('[WorkflowNewsletterSyncService] Shop -> CRM sync failed: ' . $e->getMessage());
            $this->repository->enqueueRetryJob(
                'shop',
                'crm',
                'shop_newsletter',
                $shopSubId,
                'update',
                $e->getMessage()
            );
            return null;
        } finally {
            SyncExecutionContext::leave('shop_newsletter', $shopSubId);
        }
    }

    private function persistCrmMutationToShop(int $crmRecordId, string $operation): bool
    {
        $started = (int) round(microtime(true) * 1000);
        SyncExecutionContext::enter('newsletter', $crmRecordId);

        try {
            $crmRow = $this->repository->findCrmNewsletterById($crmRecordId);
            $shopRow = $this->locateTargetShopRow($crmRecordId, $crmRow);
            $forceOptOut = $operation === 'delete'
                || $crmRow === null
                || (int) ($crmRow['special_access'] ?? 1) !== 1;
            $existingShopId = $shopRow !== null ? (int) $shopRow['id'] : null;
            if (($crmRow === null && $shopRow === null) || ($forceOptOut && $existingShopId === null)) {
                return false;
            }

            $built = $this->payloadBuilder->buildShopPayloadFromCrm($crmRow, $shopRow, $forceOptOut);
            $shopSubId = $this->upsertShopSuppressed($built['payload'], $existingShopId);
            if ($shopSubId > 0) {
                $this->finalizeSyncTrace(
                    $shopSubId,
                    $crmRecordId,
                    'crm_to_shop',
                    $existingShopId !== null ? 'PUT' : 'POST',
                    $started,
                    ['email' => $built['email'], 'status' => $built['status'], 'categories' => $built['merged_active']]
                );
            }

            return $shopSubId > 0;
        } catch (Exception $e) {
            error_log('[WorkflowNewsletterSyncService] CRM -> Shop sync failed: ' . $e->getMessage());
            $this->repository->enqueueRetryJob('crm', 'shop', 'newsletter', $crmRecordId, $operation, $e->getMessage());
            return false;
        } finally {
            SyncExecutionContext::leave('newsletter', $crmRecordId);
        }
    }

    /**
     * @param array<string, mixed>|null $crmRow
     * @return array<string, mixed>|null
     */
    private function locateTargetShopRow(int $crmRecordId, ?array $crmRow): ?array
    {
        $email = strtolower(trim((string) ($crmRow['email'] ?? '')));
        if ($email !== '') {
            $byEmail = $this->repository->findShopSubscriptionByEmail($email);
            if ($byEmail !== null) {
                return $byEmail;
            }
        }

        $mappedId = $this->identityMap?->resolveTargetId('crm', 'newsletter', $crmRecordId, 'shop', 'shop_newsletter');

        return $mappedId !== null && $mappedId > 0 ? $this->repository->findShopSubscriptionById($mappedId) : null;
    }

    /** @param array<string, mixed> $payload */
    private function upsertCrmSuppressed(array $payload, ?int $existingCrmId): int
    {
        if ($existingCrmId !== null) {
            SyncExecutionContext::enter('newsletter', $existingCrmId);
        }
        try {
            return $this->repository->upsertCrmNewsletterRecord($payload, $existingCrmId);
        } finally {
            if ($existingCrmId !== null) {
                SyncExecutionContext::leave('newsletter', $existingCrmId);
            }
        }
    }

    /** @param array<string, mixed> $payload */
    private function upsertShopSuppressed(array $payload, ?int $existingShopId): int
    {
        if ($existingShopId !== null) {
            SyncExecutionContext::enter('shop_newsletter', $existingShopId);
        }
        try {
            return $this->repository->upsertShopSubscriptionRecord($payload, $existingShopId);
        } finally {
            if ($existingShopId !== null) {
                SyncExecutionContext::leave('shop_newsletter', $existingShopId);
            }
        }
    }

    /** @param array<string, mixed> $summary */
    private function finalizeSyncTrace(
        int $shopSubId,
        int $crmId,
        string $direction,
        string $httpMethod,
        int $started,
        array $summary
    ): void {
        try {
            if ($this->identityMap !== null) {
                $hash = hash('sha256', (string) json_encode($summary));
                $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                    profileId: self::SHOP_SYNC_PROFILE_ID,
                    sourceTier: 'shop',
                    sourceModule: 'shop_newsletter',
                    sourceRecordId: $shopSubId,
                    targetTier: 'crm',
                    targetModule: 'newsletter',
                    targetRecordId: $crmId,
                    sourceVersionHash: $hash,
                    targetVersionHash: $hash,
                    lastSyncDirection: $direction
                ));
            }
        } catch (PDOException $e) {
            error_log('[WorkflowNewsletterSyncService] Identity map skip: ' . $e->getMessage());
        }

        try {
            $this->auditRepository?->log([
                'profile_id'       => self::SHOP_SYNC_PROFILE_ID,
                'direction'        => $direction,
                'source_tier'      => $direction === 'shop_to_crm' ? 'shop' : 'crm',
                'target_tier'      => $direction === 'shop_to_crm' ? 'crm' : 'shop',
                'module_name'      => $direction === 'shop_to_crm' ? 'shop_newsletter' : 'newsletter',
                'source_record_id' => $direction === 'shop_to_crm' ? $shopSubId : $crmId,
                'target_record_id' => $direction === 'shop_to_crm' ? $crmId : $shopSubId,
                'http_method'      => $httpMethod,
                'endpoint_url'     => '/internal/sync/newsletter/' . $shopSubId,
                'http_status'      => $httpMethod === 'POST' ? 201 : 200,
                'duration_ms'      => max(0, (int) round(microtime(true) * 1000) - $started),
                'request_payload'  => $summary,
                'status'           => 'success',
            ]);
        } catch (PDOException $e) {
            error_log('[WorkflowNewsletterSyncService] Audit log skip: ' . $e->getMessage());
        }
    }
}
