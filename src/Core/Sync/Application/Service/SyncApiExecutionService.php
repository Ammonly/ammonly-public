<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Application facade orchestrating record sync, retry execution, audit event reads, and active profile checks
 * for `SyncApiController` so the Presentation API layer remains free of persistence repository dependencies.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncApiExecutionService
{
    public function __construct(
        private SyncOrchestratorServiceInterface $orchestrator,
        private SyncAuditRepositoryInterface $auditRepository,
        private ?CmsOrderWorkspaceSyncService $cmsOrderSync = null,
        private ?WorkflowNewsletterSyncService $newsletterSync = null,
        private ?SyncProfileRepositoryInterface $profileRepository = null,
        private ?SyncHandlerRegistry $handlerRegistry = null,
    ) {
    }

    public function getProfileRepository(): ?SyncProfileRepositoryInterface
    {
        return $this->profileRepository;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRecentEvents(int $limit): array
    {
        $clamped = max(1, min($limit, 100));

        return array_values($this->auditRepository->findRecentEvents($clamped));
    }

    /**
     * @return array<string, mixed>
     */
    public function retrySync(int $auditId, ServerRequestInterface $request): array
    {
        return SyncExecutionContext::run(
            fn(): array => $this->orchestrator->retrySync($auditId),
            $request
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function dispatchRecordSync(
        string $sourceTier,
        string $module,
        int $recordId,
        ?int $profileId,
        string $operation,
        ServerRequestInterface $request,
    ): array {
        $hasSpecialized = $this->handlerRegistry !== null
            && $this->handlerRegistry->hasSpecializedHandler($sourceTier, $module, $operation);

        $callback = match (true) {
            $hasSpecialized => fn(): array => $this->handlerRegistry->syncRecord(
                $sourceTier,
                $module,
                $recordId,
                $profileId,
                $operation
            ),
            $this->newsletterSync !== null && $this->isNewsletterSyncRequest($sourceTier, $module)
                => fn(): array => $this->executeNewsletterSync($sourceTier, $module, $recordId, $operation),
            $this->cmsOrderSync !== null && $this->isCmsOrderSyncRequest($sourceTier, $module)
                => fn(): array => $this->executeCmsOrderSync($sourceTier, $module, $recordId, $operation),
            default => fn(): array => $this->orchestrator->syncRecord(
                $sourceTier,
                $module,
                $recordId,
                $profileId,
                $operation
            ),
        };

        return SyncExecutionContext::run($callback, $request);
    }

    public function findProfileById(int $profileId): ?SyncProfile
    {
        return $this->profileRepository?->findById($profileId);
    }

    /**
     * @return list<SyncProfile>
     */
    public function findAllActiveProfiles(): array
    {
        return $this->profileRepository !== null ? array_values($this->profileRepository->findAllActive()) : [];
    }

    private function isNewsletterSyncRequest(string $sourceTier, string $module): bool
    {
        return $module === 'cms_newsletter'
            || (in_array($sourceTier, ['workspace', 'crm'], true) && $module === 'newsletter');
    }

    /** @return array<string, mixed> */
    private function executeNewsletterSync(
        string $sourceTier,
        string $module,
        int $recordId,
        string $operation,
    ): array {
        if (in_array($sourceTier, ['cms', 'shop'], true) || $module === 'cms_newsletter') {
            $workspaceId = $this->newsletterSync?->syncShopSubscriptionToCrm($recordId);

            return $workspaceId !== null && $workspaceId > 0
                ? ['status' => 'success', 'target_record_id' => $workspaceId]
                : ['status' => 'failed', 'error' => 'CMS newsletter subscription could not be synchronized.'];
        }

        $updated = (bool) $this->newsletterSync?->syncCrmRecordToShop($recordId, $operation);

        return ['status' => 'success', 'updated' => $updated];
    }

    private function isCmsOrderSyncRequest(string $sourceTier, string $module): bool
    {
        return $module === 'cms_orders'
            || (in_array($sourceTier, ['cms', 'shop', 'workspace', 'crm'], true) && $module === 'orders');
    }

    /** @return array<string, mixed> */
    private function executeCmsOrderSync(
        string $sourceTier,
        string $module,
        int $recordId,
        string $operation,
    ): array {
        if (in_array($sourceTier, ['cms', 'shop'], true) || $module === 'cms_orders') {
            $workspaceId = $this->cmsOrderSync?->syncShopOrderToCrm($recordId);

            return $workspaceId !== null && $workspaceId > 0
                ? ['status' => 'success', 'target_record_id' => $workspaceId]
                : ['status' => 'failed', 'error' => 'CMS order could not be synchronized to Workspace.'];
        }

        $override = $operation === 'delete' ? 'cancelled' : null;
        $updated = (bool) $this->cmsOrderSync?->syncCrmOrderStatusToShop($recordId, $override);

        return ['status' => 'success', 'updated' => $updated];
    }
}
