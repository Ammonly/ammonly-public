<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Sync\Vault\Application\Service\PanelOnDemandHydrationOrchestrator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService;
use App\Modules\Workspace\Desk\Emails\Application\Task\ProcessWebmailPasswordRequestsTask;
use DomainException;
use PDO;

/**
 * Strictly One-Way Panel Sync & Control-Plane Hub (`Always Panel -> Tier System API`).
 *
 * Orchestrates cross-tier data synchronization exclusively from `Panel` by pulling
 * `{source}/system/sync/outbox`, mapping surrogate IDs & payloads, pushing batched events
 * to `{target}/system/sync/inbox` with `Idempotency-Key`, and acknowledging `{source}/system/sync/ack`.
 */
final readonly class OneWayPanelSyncHubService
{
    private AppTier $executingTier;
    private ?PDO $panelPdo;
    private FormSubmissionSyncCorrelationRecorder $formCorrelationRecorder;
    private PanelCommerceOutboxReplicator $commerceReplicator;
    private PanelOnDemandHydrationOrchestrator $hydrationOrchestrator;
    private PanelSyncInboxBatchDispatcher $inboxDispatcher;

    public function __construct(
        private TierApiClientInterface $apiClient,
        private SyncProfileRepositoryInterface $profileRepo,
        private SyncIdentityMapRepositoryInterface $identityMap,
        private SyncPayloadTransformer $transformer,
        ?AppTier $executingTier = null,
        private ?WorkflowNewsletterSyncService $newsletterSync = null,
        ?SyncAuditRepositoryInterface $auditRepo = null,
        ?PDO $panelPdo = null,
        ?PanelOnDemandHydrationOrchestrator $hydrationOrchestrator = null,
    ) {
        $this->executingTier = $executingTier ?? AppTier::from('panel');
        $this->panelPdo = $panelPdo;
        if (!$this->executingTier->isControlPlane()) {
            throw new DomainException('OneWayPanelSyncHubService may execute exclusively on the Panel tier.');
        }
        $this->formCorrelationRecorder = new FormSubmissionSyncCorrelationRecorder($this->identityMap, $auditRepo);
        $this->commerceReplicator = new PanelCommerceOutboxReplicator(
            $this->apiClient,
            $this->identityMap,
            $auditRepo,
            $panelPdo
        );
        $this->inboxDispatcher = new PanelSyncInboxBatchDispatcher(
            $this->apiClient,
            $this->identityMap,
            $this->transformer
        );
        $this->hydrationOrchestrator = $hydrationOrchestrator ?? new PanelOnDemandHydrationOrchestrator(
            $this->apiClient,
            $this->identityMap,
            $panelPdo,
            $auditRepo
        );
    }

    public static function fromPanelPdo(PDO $panelPdo, ?string $basePath = null): self
    {
        $root = $basePath ?? dirname(__DIR__, 5);
        $panel = AppTier::from('panel');
        $localSystemClient = new \App\Core\Sync\Infrastructure\Client\LocalSystemPlaneSubRequestApiClient(
            $panelPdo,
            $panel
        );
        $client = new \App\Core\Api\Client\ClusterAwareTierApiClient(
            $panel,
            $localSystemClient,
            new \App\Core\Tier\Application\Service\TierTopologyService($panelPdo),
            new \App\Core\Tier\Application\Service\ClusterPeerKeyStore($root),
            new \App\Core\Security\Cryptography\TierCryptographicSigner(),
            $root,
            actorSigner: \App\Core\Security\Cryptography\ActorTokenRuntimeFactory::createForTier($panel, $root)
        );
        $identityMap = new \App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository($panelPdo);

        return new self(
            $client,
            new \App\Core\Sync\Infrastructure\Repository\SqlSyncProfileRepository($panelPdo),
            $identityMap,
            new SyncPayloadTransformer($identityMap),
            $panel,
            WorkflowNewsletterSyncService::createFromPdo($panelPdo, $client, $root),
            new \App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository($panelPdo),
            $panelPdo
        );
    }

    public function hydrationOrchestrator(): PanelOnDemandHydrationOrchestrator
    {
        return $this->hydrationOrchestrator;
    }

    /** @param array<string, mixed> $payloadOrQuery */
    public function callSystemPlane(
        AppTier $targetTier, string $method, string $systemEndpoint,
        array $payloadOrQuery = [], ?string $idempotencyKey = null,
    ): TierApiResponse {
        $p = ApiPlane::System;
        return match (strtoupper($method)) {
            'GET'    => $this->apiClient->get($targetTier, $systemEndpoint, $payloadOrQuery, $p),
            'POST'   => $this->apiClient->post($targetTier, $systemEndpoint, $payloadOrQuery, $p, $idempotencyKey),
            'PUT'    => $this->apiClient->put($targetTier, $systemEndpoint, $payloadOrQuery, $p, $idempotencyKey),
            'DELETE' => $this->apiClient->delete($targetTier, $systemEndpoint, $p, $idempotencyKey),
            default  => throw new DomainException(sprintf('Unsupported HTTP verb [%s].', $method)),
        };
    }

    /**
     * Drains one outbox batch from `$sourceTier`, replicates to `$targetTier`, and acknowledges `$sourceTier`.
     *
     * @return array{pulled: int, acked: int, failed: int}
     */
    public function drainTierOutbox(
        AppTier $sourceTier,
        AppTier $targetTier,
        ?int $profileId = null,
        int $limit = 50,
    ): array {
        $profile = $this->resolveProfileForPair($sourceTier, $targetTier, $profileId);
        if ($profile === null || !$profile->isActive) {
            return ['pulled' => 0, 'acked' => 0, 'failed' => 0];
        }

        $outboxRes = $this->apiClient->get(
            $sourceTier,
            '/sync/outbox',
            ['limit' => max(1, min(100, $limit))],
            ApiPlane::System
        );
        $rawItems = is_array($outboxRes->data['items'] ?? null) ? $outboxRes->data['items'] : [];
        if (!$outboxRes->isSuccessful() || $rawItems === []) {
            return ['pulled' => 0, 'acked' => 0, 'failed' => 0];
        }

        [$ackedUuids, $failedMap, $mappedBatch] = $this->partitionOutboxItems(
            $sourceTier,
            $targetTier,
            $profile,
            $rawItems
        );
        $this->inboxDispatcher->dispatchBatch(
            $sourceTier,
            $targetTier,
            $profile,
            $mappedBatch,
            $ackedUuids,
            $failedMap
        );

        $ackRes = $this->apiClient->post(
            $sourceTier,
            '/sync/ack',
            ['acked_uuids' => $ackedUuids, 'failed' => $failedMap],
            ApiPlane::System
        );
        if (!$ackRes->isSuccessful()) {
            error_log(sprintf(
                '[OneWayPanelSyncHubService] Failed acknowledging %s outbox (HTTP %d): %s',
                $sourceTier->value,
                $ackRes->statusCode,
                $ackRes->error ?? 'unknown error'
            ));
        }

        return [
            'pulled' => count($rawItems),
            'acked'  => $ackRes->isSuccessful() ? count($ackedUuids) : 0,
            'failed' => count($failedMap),
        ];
    }

    /**
     * @param list<mixed> $rawItems
     * @return array{0: list<string>, 1: array<string, string>, 2: list<array<string, mixed>>}
     */
    private function partitionOutboxItems(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $rawItems,
    ): array {
        [$ackedUuids, $failedMap, $mappedBatch] = [[], [], []];
        foreach ($rawItems as $item) {
            $uuid = is_array($item) ? trim((string) ($item['event_uuid'] ?? '')) : '';
            if ($uuid === '') {
                continue;
            }
            $special = $this->tryReplicateSpecialOutboxItem($sourceTier, $targetTier, $profile, $item, $uuid);
            if ($special['handled']) {
                if ($special['error'] === null) {
                    $ackedUuids[] = $uuid;
                } else {
                    $failedMap[$uuid] = $special['error'];
                }
                continue;
            }
            $prepared = $this->inboxDispatcher->prepareMappedItem($sourceTier, $targetTier, $profile, $item, $uuid);
            if ($prepared === null) {
                $ackedUuids[] = $uuid;
            } else {
                $mappedBatch[] = $prepared;
            }
        }

        return [$ackedUuids, $failedMap, $mappedBatch];
    }

    /**
     * @param array<string, mixed> $item
     * @return array{handled: bool, error: ?string}
     */
    private function tryReplicateSpecialOutboxItem(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $item,
        string $uuid,
    ): array {
        $vaultOutcome = $this->hydrationOrchestrator->tryHandleOutboxEvent(
            $sourceTier,
            $targetTier,
            $profile,
            $item,
            $uuid
        );
        if ($vaultOutcome['handled']) {
            return $vaultOutcome;
        }
        $commerceOutcome = $this->commerceReplicator->tryReplicate($sourceTier, $targetTier, $profile, $item);
        if ($commerceOutcome['handled']) {
            return $commerceOutcome;
        }
        $sourceModule = (string) ($item['module_name'] ?? '');
        $sourceRecordId = (int) ($item['record_id'] ?? 0);
        $operation = (string) ($item['operation'] ?? 'upsert');
        $rawPayload = is_array($item['payload'] ?? null) ? $item['payload'] : [];

        return match (true) {
            $sourceModule === WebmailPasswordChangeService::OUTBOX_MODULE_REQUEST => [
                'handled' => true,
                'error'   => (new ProcessWebmailPasswordRequestsTask($this->panelPdo, $this))
                    ->processClaimedHubEvent($this, $sourceTier, $item, $uuid),
            ],
            $this->newsletterSync !== null
                && $sourceRecordId > 0
                && in_array($sourceModule, ['cms_newsletter', 'newsletter'], true) => [
                'handled' => true,
                'error'   => $this->replicateNewsletterOutboxItem($sourceTier, $sourceRecordId, $operation),
            ],
            $this->isCmsFormsReplication($sourceModule, $sourceTier, $targetTier, $profile) => [
                'handled' => true,
                'error'   => $this->formCorrelationRecorder->replicateViaSystemApi(
                    $this->apiClient,
                    $sourceTier,
                    $targetTier,
                    $profile,
                    [
                        'record_id' => $sourceRecordId,
                        'operation' => $operation,
                        'payload'   => $rawPayload,
                        'uuid'      => $uuid,
                    ]
                ),
            ],
            default => ['handled' => false, 'error' => null],
        };
    }

    private function isCmsFormsReplication(
        string $sourceModule,
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
    ): bool {
        return $sourceModule === 'cms_forms'
            && ($sourceTier->hasCapability('cms') || $sourceTier->descriptor()->exposesGuestPlane())
            && $targetTier->hasCapability('workspace')
            && ($profile->hasModule('cms_forms') || $profile->hasModule('forms'));
    }

    private function resolveProfileForPair(AppTier $sourceTier, AppTier $targetTier, ?int $profileId): ?SyncProfile
    {
        if ($profileId !== null) {
            $explicit = $this->profileRepo->findById($profileId);

            return ($explicit !== null && $this->profileMatchesPair($explicit, $sourceTier, $targetTier))
                ? $explicit
                : null;
        }
        foreach ($this->profileRepo->findAllActive() as $candidate) {
            if ($candidate->isActive && $this->profileMatchesPair($candidate, $sourceTier, $targetTier)) {
                return $candidate;
            }
        }

        return null;
    }

    private function profileMatchesPair(SyncProfile $profile, AppTier $sourceTier, AppTier $targetTier): bool
    {
        $src = AppTier::tryFromProfile($profile->sourceTier)->value ?? strtolower(trim($profile->sourceTier));
        $tgt = AppTier::tryFromProfile($profile->targetTier)->value ?? strtolower(trim($profile->targetTier));
        $isForward = $src === $sourceTier->value && $tgt === $targetTier->value;
        $isReverse = $src === $targetTier->value && $tgt === $sourceTier->value;
        if (!$isForward && !$isReverse) {
            return false;
        }

        return match (true) {
            $profile->direction === \App\Core\Sync\Domain\Model\SyncDirection::BIDIRECTIONAL => true,
            $sourceTier->hasCapability('workspace') => $profile->direction->allowsWorkspaceToCms(),
            $targetTier->hasCapability('workspace') => $profile->direction->allowsCmsToWorkspace(),
            default => $isForward,
        };
    }

    private function replicateNewsletterOutboxItem(
        AppTier $sourceTier,
        int $sourceRecordId,
        string $operation,
    ): ?string {
        if ($this->newsletterSync === null) {
            return 'Newsletter sync service unavailable.';
        }
        if ($sourceTier->hasCapability('cms') || $sourceTier->descriptor()->exposesGuestPlane()) {
            $ok = $this->newsletterSync->syncShopSubscriptionToCrm($sourceRecordId) !== null;

            return $this->formatNewsletterSyncError($ok, $operation, 'CMS -> Workspace');
        }

        return $sourceTier->hasCapability('workspace')
            ? $this->formatNewsletterSyncError(
                $this->newsletterSync->syncCrmRecordToShop($sourceRecordId, $operation),
                $operation,
                'Workspace -> CMS'
            )
            : null;
    }

    private function formatNewsletterSyncError(bool $ok, string $operation, string $direction): ?string
    {
        if ($ok || $operation === 'delete' || $this->newsletterSync === null) {
            return null;
        }
        $detail = $this->newsletterSync->consumeLastSyncError();

        return $detail !== null
            ? "{$direction} newsletter sync failed: {$detail}"
            : "{$direction} newsletter sync deferred.";
    }
}
