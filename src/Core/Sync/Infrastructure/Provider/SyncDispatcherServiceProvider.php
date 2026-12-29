<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Sync\Application\Handler\CmsCartSyncTargetHandler;
use App\Core\Sync\Application\Handler\CmsErpMirrorSyncTargetHandler;
use App\Core\Sync\Application\Handler\CmsInquirySyncTargetHandler;
use App\Core\Sync\Application\Handler\CmsReviewSyncTargetHandler;
use App\Core\Sync\Application\Service\CmsCartWorkspaceSyncService;
use App\Core\Sync\Application\Service\CmsErpMirrorSyncService;
use App\Core\Sync\Application\Service\CmsInquiryWorkspaceSyncService;
use App\Core\Sync\Application\Service\CmsOrderWorkspaceSyncService;
use App\Core\Sync\Application\Service\CmsReviewWorkspaceSyncService;
use App\Core\Sync\Application\Service\SyncEligibilityGuard;
use App\Core\Sync\Application\Service\SyncHandlerRegistry;
use App\Core\Sync\Application\Service\SyncIdentityOwnershipBridgeService;
use App\Core\Sync\Application\Service\SyncOrchestratorService;
use App\Core\Sync\Application\Service\SyncPayloadTransformer;
use App\Core\Sync\Application\Service\SyncRecordIdMapperService;
use App\Core\Sync\Application\Service\WorkflowNewsletterSyncService;
use App\Core\Sync\Infrastructure\Client\ClusterSyncPeerClientFactory;
use App\Core\Sync\Infrastructure\Repository\SqlSyncActorRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository;
use App\Core\Sync\Infrastructure\Repository\SqlSyncProfileRepository;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\SyncProfiles\Application\Service\SyncProfileStudioService;

/**
 * Infrastructure service provider assembling the cross-tier synchronization dependency graph.
 *
 * Isolates PDO repository instantiation and paired cluster peer HTTP client construction
 * (`ClusterSyncPeerClientFactory` with HMAC keys and `$allowLocalSystemFallback = false`)
 * strictly outside Presentation without importing any Presentation classes.
 *
 * @package App\Core\Sync\Infrastructure\Provider
 */
final readonly class SyncDispatcherServiceProvider
{
    /**
     * @return array{
     *     orchestrator: SyncOrchestratorService,
     *     auditRepo: SqlSyncAuditRepository,
     *     profileRepo: SqlSyncProfileRepository,
     *     shopOrderSyncService: CmsOrderWorkspaceSyncService,
     *     newsletterSyncService: WorkflowNewsletterSyncService,
     *     handlerRegistry: SyncHandlerRegistry,
     *     peerKeyStore: ClusterPeerKeyStore,
     *     profileStudioService: SyncProfileStudioService
     * }
     */
    public static function buildServices(
        BootstrapRouteDispatcher $d,
        ?ClusterPeerKeyStore $peerKeyStore = null,
    ): array {
        $pdo = $d->centralEngineApiController->getCrudService()->getPersistenceManager()->getPdo();

        $profileRepo = new SqlSyncProfileRepository($pdo);
        $identityMap = new SqlSyncIdentityMapRepository($pdo);
        $auditRepo = new SqlSyncAuditRepository($pdo);
        $actorRepo = new SqlSyncActorRepository($pdo);

        $resolvedKeyStore = $peerKeyStore ?? new ClusterPeerKeyStore();
        $peerClientFactory = new ClusterSyncPeerClientFactory($resolvedKeyStore);
        $workspaceClient = $peerClientFactory->createForTier(
            AppTier::from('workspace'),
            allowLocalSystemFallback: false
        );
        $cmsClient = $peerClientFactory->createOptionalForTier(AppTier::from('cms'));

        $eligibility = new SyncEligibilityGuard($workspaceClient);
        $transformer = new SyncPayloadTransformer($identityMap, $actorRepo);
        $ownershipBridge = new SyncIdentityOwnershipBridgeService($pdo);
        $idMapper = new SyncRecordIdMapperService($identityMap, $pdo);

        $orchestrator = new SyncOrchestratorService(
            $profileRepo,
            $identityMap,
            $auditRepo,
            $eligibility,
            $transformer,
            $workspaceClient,
            $ownershipBridge,
            $idMapper,
            $cmsClient,
            null,
            null,
            $peerClientFactory
        );

        $handlerRegistry = new SyncHandlerRegistry(
            [
                new CmsInquirySyncTargetHandler(CmsInquiryWorkspaceSyncService::createFromPdo($pdo)),
                new CmsCartSyncTargetHandler(CmsCartWorkspaceSyncService::createFromPdo($pdo)),
                new CmsReviewSyncTargetHandler(CmsReviewWorkspaceSyncService::createFromPdo($pdo)),
                new CmsErpMirrorSyncTargetHandler(CmsErpMirrorSyncService::createFromPdo($pdo)),
            ],
            $orchestrator
        );

        return [
            'orchestrator' => $orchestrator,
            'auditRepo' => $auditRepo,
            'profileRepo' => $profileRepo,
            'shopOrderSyncService' => CmsOrderWorkspaceSyncService::createFromPdo($pdo),
            'newsletterSyncService' => WorkflowNewsletterSyncService::createFromPdo($pdo),
            'handlerRegistry' => $handlerRegistry,
            'peerKeyStore' => $resolvedKeyStore,
            'profileStudioService' => new SyncProfileStudioService($pdo, $profileRepo),
        ];
    }
}
