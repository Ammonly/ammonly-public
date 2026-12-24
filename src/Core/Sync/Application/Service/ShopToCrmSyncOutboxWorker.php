<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Domain\Repository\ShopSyncOutboxRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\PanelShopTierConnectionPool;
use App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Service\PostSyncEvictionService;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Claims due entries from `s_core_sync_outbox` and dispatches debounced/immediate Shop -> CRM sync jobs
 * with configurable stale lock reclamation and max attempts (`#8 settings_parameters`).
 */
final readonly class ShopToCrmSyncOutboxWorker
{
    private const int FALLBACK_MAX_ATTEMPTS = 5;
    private const int FALLBACK_STALE_LOCK_SECONDS = 300;

    public function __construct(
        private ShopSyncOutboxRepositoryInterface $outboxRepository,
        private ShopInquiryCrmSyncService $inquirySync,
        private ShopCartCrmSyncService $cartSync,
        private ?SyncHandlerRegistry $handlerRegistry = null,
        private ?ShopErpMirrorSyncService $erpMirrorSync = null,
        private ?ShopOrderCrmSyncService $orderSync = null,
        private ?PDO $pdo = null,
        private ?WorkflowNewsletterSyncService $newsletterSync = null,
    ) {
    }

    public static function createFromPdo(PDO $pdo, ?SyncHandlerRegistry $handlerRegistry = null): self
    {
        $pool = PanelShopTierConnectionPool::fromEnvironment($pdo);

        return new self(
            new SqlShopSyncOutboxRepository($pool->shop()),
            ShopInquiryCrmSyncService::createFromPdo($pdo),
            ShopCartCrmSyncService::createFromPdo($pdo),
            $handlerRegistry,
            ShopErpMirrorSyncService::createFromPdo($pdo),
            ShopOrderCrmSyncService::createFromPdo($pdo),
            $pdo,
            WorkflowNewsletterSyncService::createFromPdo($pdo)
        );
    }

    /** @return array{processed: int, failed: int} */
    public function processDueBatch(int $limit = 50): array
    {
        if (!$this->outboxRepository->hasOutboxTable()) {
            return ['processed' => 0, 'failed' => 0];
        }

        $staleSeconds = max(1, RuntimeSettingResolver::getInt(
            'sync.outbox_stale_lease_seconds',
            $this->pdo,
            AppTier::shop()->prefix(),
            RuntimeSettingResolver::getInt(
                'sync.outbox_stale_lease_seconds',
                $this->pdo,
                AppTier::panel()->prefix(),
                self::FALLBACK_STALE_LOCK_SECONDS
            )
        ));
        $maxAttempts = max(1, RuntimeSettingResolver::getInt(
            'sync.outbox_max_attempts',
            $this->pdo,
            AppTier::shop()->prefix(),
            RuntimeSettingResolver::getInt(
                'sync.outbox_max_attempts',
                $this->pdo,
                AppTier::panel()->prefix(),
                self::FALLBACK_MAX_ATTEMPTS
            )
        ));

        $this->outboxRepository->reclaimStaleLocks($staleSeconds);
        $jobs = $this->outboxRepository->claimDueBatch($limit);
        [$processed, $failed] = [0, 0];

        foreach ($jobs as $job) {
            $jobId = (int) ($job['id'] ?? 0);
            $entityType = strtolower(trim((string) ($job['entity_type'] ?? '')));
            $entityId = (int) ($job['entity_id'] ?? 0);
            $operation = strtolower(trim((string) ($job['operation'] ?? 'update'))) ?: 'update';
            $attempts = max(0, (int) ($job['attempts'] ?? 0));

            if ($jobId <= 0) {
                continue;
            }
            if ($entityId <= 0) {
                $this->outboxRepository->markRetryOrFailed(
                    $jobId,
                    sprintf(
                        'Invalid outbox entity_id (%d) for %s.',
                        $entityId,
                        $entityType !== '' ? $entityType : 'unknown'
                    ),
                    0,
                    true
                );
                $failed++;
                continue;
            }

            if ($this->executeSingleJob($jobId, $entityType, $entityId, $operation, $attempts, $maxAttempts)) {
                $processed++;
            } else {
                $failed++;
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    private function executeSingleJob(
        int $jobId,
        string $entityType,
        int $entityId,
        string $operation,
        int $attempts,
        int $maxAttempts,
    ): bool {
        try {
            $ok = $this->dispatchOutboxEntity($entityType, $entityId, $operation);
            if ($ok) {
                $this->outboxRepository->markCompleted($jobId);
                if ($this->pdo instanceof PDO) {
                    $shopPdo = PanelShopTierConnectionPool::fromEnvironment($this->pdo)->shop();
                    (new PostSyncEvictionService($shopPdo))->evictAfterOutboxJobCompleted(AppTier::shop(), $jobId);
                }

                return true;
            }

            $backoff = $this->computeBackoffSeconds($attempts);
            $this->outboxRepository->markRetryOrFailed(
                $jobId,
                sprintf('Target sync skipped or returned null for %s #%d.', $entityType, $entityId),
                $backoff,
                ($attempts + 1) >= $maxAttempts
            );

            return false;
        } catch (Exception $e) {
            error_log('[ShopToCrmSyncOutboxWorker] Outbox job #' . $jobId . ' failed: ' . $e->getMessage());
            $backoff = $this->computeBackoffSeconds($attempts);
            $this->outboxRepository->markRetryOrFailed(
                $jobId,
                $e->getMessage(),
                $backoff,
                ($attempts + 1) >= $maxAttempts
            );

            return false;
        }
    }

    private function dispatchOutboxEntity(string $entityType, int $entityId, string $operation): bool
    {
        $salesDispatched = match (true) {
            in_array($entityType, ['shop_inquiry', 'shop_inquiries'], true) =>
                $this->inquirySync->syncShopInquiryToCrm($entityId) !== null,
            in_array($entityType, ['shop_cart', 'shop_carts'], true) =>
                $this->cartSync->syncShopCartToCrm($entityId) !== null,
            in_array($entityType, ['shop_order', 'shop_orders', 'orders'], true) && $this->orderSync !== null =>
                $this->orderSync->syncShopOrderToCrm($entityId) !== null,
            in_array($entityType, ['shop_newsletter', 'shop_newsletter_subscriptions'], true)
                && $this->newsletterSync !== null =>
                $this->newsletterSync->syncShopSubscriptionToCrm($entityId) !== null,
            in_array($entityType, ['shop_lead', 'shop_leads'], true) && $this->pdo instanceof PDO =>
                $this->syncLocalShopLeadToCrm($entityId),
            in_array($entityType, ['shop_review', 'shop_reviews'], true)
                && $this->handlerRegistry === null
                && $this->pdo instanceof PDO =>
                ShopReviewCrmSyncService::createFromPdo($this->pdo)->syncShopReviewToCrm($entityId) !== null,
            default => $this->erpMirrorSync !== null
                ? $this->dispatchErpMirrorEntity($entityType, $entityId)
                : null,
        };
        if ($salesDispatched !== null) {
            return $salesDispatched;
        }

        if (
            $this->handlerRegistry !== null
            && $this->handlerRegistry->hasSpecializedHandler('shop', $entityType, $operation)
        ) {
            $result = $this->handlerRegistry->syncRecord('shop', $entityType, $entityId, null, $operation);
            return ($result['status'] ?? '') === 'success';
        }

        return false;
    }

    private function dispatchErpMirrorEntity(string $entityType, int $entityId): ?bool
    {
        if (in_array($entityType, ['shop_appointment', 'shop_appointments'], true)) {
            $res = $this->erpMirrorSync?->syncShopAppointmentToCrm($entityId);
            return is_array($res) && in_array($res['status'] ?? '', ['success', 'conflict'], true);
        }

        return match (true) {
            in_array($entityType, ['shop_ticket', 'shop_tickets'], true) =>
                $this->erpMirrorSync?->syncShopTicketToCrm($entityId) !== null,
            in_array($entityType, ['shop_ticket_comment', 'shop_ticket_comments'], true) =>
                $this->erpMirrorSync?->syncShopTicketCommentToCrm($entityId) !== null,
            in_array($entityType, ['shop_return', 'shop_returns'], true) =>
                $this->erpMirrorSync?->syncShopReturnToCrm($entityId) !== null,
            in_array($entityType, ['shop_customer', 'shop_customers'], true) =>
                $this->erpMirrorSync?->syncShopCustomerToCrm($entityId) !== null,
            in_array($entityType, ['shop_complaint', 'shop_complaints'], true) =>
                $this->erpMirrorSync?->syncShopComplaintToTickets($entityId) !== null,
            in_array($entityType, ['shop_complaint_comment', 'shop_complaint_comments'], true) =>
                $this->erpMirrorSync?->syncShopComplaintCommentToTickets($entityId) !== null,
            in_array($entityType, ['shop_quote', 'shop_quotes'], true) =>
                $this->erpMirrorSync?->syncShopQuoteToCrm($entityId) !== null,
            default => null,
        };
    }

    private function syncLocalShopLeadToCrm(int $leadId): bool
    {
        if (!$this->pdo instanceof PDO) {
            return false;
        }
        $pool = PanelShopTierConnectionPool::fromEnvironment($this->pdo);
        $leadRepo = new \App\Modules\Shop\Leads\Infrastructure\Repository\SqlShopLeadSubmissionRepository(
            $pool->shop(),
            AppTier::shop()
        );
        $row = $leadRepo->findById($leadId);
        if ($row === null) {
            return false;
        }

        $uuid = trim((string) ($row['event_uuid'] ?? ''));
        $idMap = new \App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository($pool->panel());
        $recorder = new ShopLeadSyncCorrelationRecorder(
            $idMap,
            new \App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository($pool->panel())
        );
        $existingInq = $recorder->resolveExistingInquiryId('shop', $leadId, 'crm');
        $res = (new ShopLeadSubmissionSyncTargetHandler(
            $pool->crm(),
            new CrmIdentityResolverService($pool->crm(), null, $idMap)
        ))->applyLeadPayload($row, $uuid, $existingInq);

        $synced = $res['inquiry_id'] > 0;
        if ($synced) {
            if ($uuid !== '') {
                $leadRepo->markSyncOutcomeByEventUuid($uuid, 'synced');
            }
            $recorder->recordSuccess(2, $leadId, $res['inquiry_id'], $row, $res, [
                'endpoint_url' => '/internal/sync/shop-leads/' . $leadId,
                'http_status'  => 201,
                'event_uuid'   => $uuid,
            ]);
        }

        return $synced;
    }

    private function computeBackoffSeconds(int $attempts): int
    {
        return min(3600, 30 * (2 ** min(7, $attempts)));
    }
}
