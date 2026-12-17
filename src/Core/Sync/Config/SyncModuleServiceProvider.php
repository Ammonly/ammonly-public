<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Sync\Application\Handler\{
    ShopCartSyncTargetHandler, ShopErpMirrorSyncTargetHandler, ShopInquirySyncTargetHandler,
    ShopNewsletterSyncTargetHandler, ShopOrderSyncTargetHandler, ShopReviewSyncTargetHandler,
};
use App\Core\Sync\Application\Listener\SyncRecordLifecycleListener;
use App\Core\Sync\Application\Service\{
    CrmIdentityResolverService, HelpdeskUserProvisioningService, ShopOrderCrmSyncService,
    ShopSyncOutboxService, SyncActorRegistryService, SyncChangeJournalService, SyncEligibilityGuard,
    SyncHandlerRegistry, SyncIdentityOwnershipBridgeService, SyncOrchestratorService,
    SyncOrchestratorServiceInterface, SyncPayloadTransformer, SyncQueueProcessor,
    SyncRecordIdMapperService, WorkflowNewsletterSyncService,
};
use App\Core\Sync\Application\Task\SyncQueueWorkerTask;
use App\Core\Sync\Domain\Repository\{
    DeclarativeSyncCatalogReaderInterface, RecordSyncAuditRepositoryInterface, ShopOrderSyncRepositoryInterface,
    ShopSyncOutboxRepositoryInterface, SyncActorRepositoryInterface, SyncAuditRepositoryInterface,
    SyncChangeJournalRepositoryInterface, SyncIdentityMapRepositoryInterface,
    SyncIdentityOwnershipRepositoryInterface, SyncProfileRepositoryInterface, SyncQueueRepositoryInterface,
    SyncTopologyRepositoryInterface, TicketEmailSyncRepositoryInterface, WorkflowCrossTierRepositoryInterface,
    WorkflowNewsletterSyncRepositoryInterface,
};
use App\Core\Sync\Domain\Service\{ShopOrderCrmPayloadBuilder, ShopOrderStatusSyncMapper};
use App\Core\Sync\Infrastructure\Client\ClusterSyncPeerClientFactory;
use App\Core\Sync\Infrastructure\Repository\{
    HttpShopOrderSyncRepository, HttpWorkflowNewsletterSyncRepository, SqlNewsletterSystemSyncRepository,
    SqlRecordSyncAuditRepository, SqlShopCustomerSyncHelper, SqlShopOrderSyncRepository,
    SqlShopSyncOutboxRepository, SqlSyncActorRepository, SqlSyncAuditRepository,
    SqlSyncChangeJournalRepository, SqlSyncIdentityMapRepository, SqlSyncIdentityOwnershipRepository,
    SqlSyncProfileRepository, SqlSyncQueueRepository, SqlSyncTopologyRepository,
    SqlTicketEmailSyncRepository, SqlWorkflowCrossTierRepository, SqlWorkflowNewsletterSyncRepository,
};
use App\Core\Sync\Presentation\Api\SyncApiController;
use App\Core\Sync\Presentation\Cli\{SyncQueueWorkerConsoleCommand, SyncRecordConsoleCommand};
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Di\ServiceProviderInterface;

/**
 * Yii3 Dependency Injection Service Provider for Synchronization subsystem.
 *
 * @package App\Core\Sync\Config
 */
final class SyncModuleServiceProvider implements ServiceProviderInterface
{
    /** @return array<string, mixed> */
    public function getDefinitions(): array
    {
        return array_merge(
            $this->getRepositoryDefinitions(),
            $this->getDomainAndApplicationServiceDefinitions(),
            ShopSalesSyncDefinitions::getDefinitions(),
            $this->getPresentationAndWorkerDefinitions()
        );
    }

    /** @return array<string, mixed> */
    private function getRepositoryDefinitions(): array
    {
        return [
            SqlSyncProfileRepository::class => static fn(ContainerInterface $c): SqlSyncProfileRepository
                => new SqlSyncProfileRepository(
                    $c->get(PDO::class),
                    $c->has(CacheInterface::class) ? $c->get(CacheInterface::class) : null
                ),
            SyncProfileRepositoryInterface::class => static fn(ContainerInterface $c): SyncProfileRepositoryInterface
                => $c->get(SqlSyncProfileRepository::class),
            SqlSyncIdentityMapRepository::class => static fn(PDO $pdo): SqlSyncIdentityMapRepository
                => new SqlSyncIdentityMapRepository($pdo),
            SyncIdentityMapRepositoryInterface::class => static fn(
                ContainerInterface $c
            ): SyncIdentityMapRepositoryInterface => $c->get(SqlSyncIdentityMapRepository::class),
            SqlSyncAuditRepository::class => static fn(PDO $pdo): SqlSyncAuditRepository
                => new SqlSyncAuditRepository($pdo),
            SyncAuditRepositoryInterface::class => static fn(ContainerInterface $c): SyncAuditRepositoryInterface
                => $c->get(SqlSyncAuditRepository::class),
            SqlSyncActorRepository::class => static fn(PDO $pdo): SqlSyncActorRepository
                => new SqlSyncActorRepository($pdo),
            SyncActorRepositoryInterface::class => static fn(ContainerInterface $c): SyncActorRepositoryInterface
                => $c->get(SqlSyncActorRepository::class),
            SqlSyncTopologyRepository::class => static fn(PDO $pdo): SqlSyncTopologyRepository
                => new SqlSyncTopologyRepository($pdo),
            SyncTopologyRepositoryInterface::class => static fn(ContainerInterface $c): SyncTopologyRepositoryInterface
                => $c->get(SqlSyncTopologyRepository::class),
            SqlSyncChangeJournalRepository::class => static fn(PDO $pdo): SqlSyncChangeJournalRepository
                => new SqlSyncChangeJournalRepository($pdo),
            SyncChangeJournalRepositoryInterface::class => static fn(
                ContainerInterface $c
            ): SyncChangeJournalRepositoryInterface => $c->get(SqlSyncChangeJournalRepository::class),
            SqlSyncQueueRepository::class => static fn(PDO $pdo): SqlSyncQueueRepository
                => new SqlSyncQueueRepository($pdo),
            SyncQueueRepositoryInterface::class => static fn(ContainerInterface $c): SyncQueueRepositoryInterface
                => $c->get(SqlSyncQueueRepository::class),
            SqlShopSyncOutboxRepository::class => static fn(PDO $pdo): SqlShopSyncOutboxRepository
                => new SqlShopSyncOutboxRepository($pdo),
            ShopSyncOutboxRepositoryInterface::class => static fn(
                ContainerInterface $c
            ): ShopSyncOutboxRepositoryInterface => $c->get(SqlShopSyncOutboxRepository::class),
            SqlTicketEmailSyncRepository::class => static fn(PDO $pdo): SqlTicketEmailSyncRepository
                => new SqlTicketEmailSyncRepository($pdo),
            TicketEmailSyncRepositoryInterface::class => static fn(
                ContainerInterface $c
            ): TicketEmailSyncRepositoryInterface => $c->get(SqlTicketEmailSyncRepository::class),
            SqlSyncIdentityOwnershipRepository::class => static fn(PDO $pdo): SqlSyncIdentityOwnershipRepository
                => new SqlSyncIdentityOwnershipRepository($pdo),
            SyncIdentityOwnershipRepositoryInterface::class => static fn(
                ContainerInterface $c
            ): SyncIdentityOwnershipRepositoryInterface => $c->get(SqlSyncIdentityOwnershipRepository::class),
            SqlRecordSyncAuditRepository::class => static fn(PDO $pdo): SqlRecordSyncAuditRepository
                => new SqlRecordSyncAuditRepository($pdo),
            RecordSyncAuditRepositoryInterface::class => static fn(
                ContainerInterface $c
            ): RecordSyncAuditRepositoryInterface => $c->get(SqlRecordSyncAuditRepository::class),
            SqlWorkflowCrossTierRepository::class => static fn(PDO $pdo): SqlWorkflowCrossTierRepository
                => new SqlWorkflowCrossTierRepository($pdo),
            WorkflowCrossTierRepositoryInterface::class => static fn(
                ContainerInterface $c
            ): WorkflowCrossTierRepositoryInterface => $c->get(SqlWorkflowCrossTierRepository::class),
            ClusterSyncPeerClientFactory::class => static fn(): ClusterSyncPeerClientFactory
                => new ClusterSyncPeerClientFactory(),
            CrmIdentityResolverService::class => static function (ContainerInterface $c): CrmIdentityResolverService {
                $peerFactory = $c->get(ClusterSyncPeerClientFactory::class);
                return new CrmIdentityResolverService(
                    $c->has(PDO::class) ? $c->get(PDO::class) : null,
                    $peerFactory->createOptionalForTier(AppTier::from('crm')),
                    $c->has(PDO::class) ? $c->get(SyncIdentityMapRepositoryInterface::class) : null
                );
            },
            SqlShopCustomerSyncHelper::class => static fn(ContainerInterface $c): SqlShopCustomerSyncHelper
                => new SqlShopCustomerSyncHelper($c->get(PDO::class), $c->get(CrmIdentityResolverService::class)),
            SqlShopOrderSyncRepository::class => static fn(ContainerInterface $c): SqlShopOrderSyncRepository
                => new SqlShopOrderSyncRepository($c->get(PDO::class), $c->get(SqlShopCustomerSyncHelper::class)),
            ShopOrderSyncRepositoryInterface::class =>
                static function (ContainerInterface $c): ShopOrderSyncRepositoryInterface {
                    $peerFactory = $c->get(ClusterSyncPeerClientFactory::class);
                    return new HttpShopOrderSyncRepository(
                        $c->get(SqlShopOrderSyncRepository::class),
                        $peerFactory->createOptionalForTier(AppTier::from('crm')),
                        $peerFactory->createOptionalForTier(AppTier::from('shop'))
                    );
                },
            SqlWorkflowNewsletterSyncRepository::class => static fn(PDO $pdo): SqlWorkflowNewsletterSyncRepository
                => SqlWorkflowNewsletterSyncRepository::fromPanelEnvironment($pdo),
            SqlNewsletterSystemSyncRepository::class => static fn(PDO $pdo): SqlNewsletterSystemSyncRepository
                => new SqlNewsletterSystemSyncRepository($pdo),
            WorkflowNewsletterSyncRepositoryInterface::class =>
                fn(ContainerInterface $c): WorkflowNewsletterSyncRepositoryInterface
                    => $this->buildWorkflowNewsletterRepository($c),
        ];
    }

    private function buildWorkflowNewsletterRepository(ContainerInterface $c): WorkflowNewsletterSyncRepositoryInterface
    {
        $peerFactory = $c->get(ClusterSyncPeerClientFactory::class);
        $sysClient = $c->has(\App\Core\Api\Client\TierApiClientInterface::class)
            ? $c->get(\App\Core\Api\Client\TierApiClientInterface::class)
            : null;
        [$crmUrl] = $peerFactory->resolveEndpointAndToken(AppTier::from('crm'));
        [$shopUrl] = $peerFactory->resolveEndpointAndToken(AppTier::from('shop'));
        $crmClient = $sysClient !== null && $crmUrl !== ''
            ? $sysClient
            : $peerFactory->createOptionalForTier(AppTier::from('crm'));
        $shopClient = $sysClient !== null && $shopUrl !== ''
            ? $sysClient
            : $peerFactory->createOptionalForTier(AppTier::from('shop'));

        return new HttpWorkflowNewsletterSyncRepository(
            $c->get(SqlWorkflowNewsletterSyncRepository::class),
            $crmClient,
            $shopClient,
            $c->has(PDO::class) ? $c->get(SqlNewsletterSystemSyncRepository::class) : null
        );
    }

    /** @return array<string, mixed> */
    private function getDomainAndApplicationServiceDefinitions(): array
    {
        return [
            ShopSyncOutboxService::class => static fn(ContainerInterface $c): ShopSyncOutboxService
                => new ShopSyncOutboxService(
                    $c->get(ShopSyncOutboxRepositoryInterface::class),
                    $c->has(PDO::class) ? $c->get(PDO::class) : null
                ),
            ShopOrderStatusSyncMapper::class => static fn(ContainerInterface $c): ShopOrderStatusSyncMapper
                => new ShopOrderStatusSyncMapper($c->get(DeclarativeSyncCatalogReaderInterface::class)),
            ShopOrderCrmPayloadBuilder::class => static fn(ContainerInterface $c): ShopOrderCrmPayloadBuilder
                => new ShopOrderCrmPayloadBuilder($c->get(ShopOrderStatusSyncMapper::class)),
            ShopOrderCrmSyncService::class => static fn(ContainerInterface $c): ShopOrderCrmSyncService
                => new ShopOrderCrmSyncService(
                    $c->get(ShopOrderSyncRepositoryInterface::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(ShopOrderStatusSyncMapper::class),
                    $c->get(ShopOrderCrmPayloadBuilder::class)
                ),
            WorkflowNewsletterSyncService::class => static fn(ContainerInterface $c): WorkflowNewsletterSyncService
                => new WorkflowNewsletterSyncService(
                    $c->get(WorkflowNewsletterSyncRepositoryInterface::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class)
                ),
            SyncEligibilityGuard::class => static fn(ContainerInterface $c): SyncEligibilityGuard
                => new SyncEligibilityGuard(
                    $c->get(ClusterSyncPeerClientFactory::class)->createForTier(AppTier::from('crm'))
                ),
            SyncPayloadTransformer::class => static fn(ContainerInterface $c): SyncPayloadTransformer
                => new SyncPayloadTransformer(
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncActorRepositoryInterface::class)
                ),
            SyncActorRegistryService::class => static fn(ContainerInterface $c): SyncActorRegistryService
                => new SyncActorRegistryService($c->get(SyncActorRepositoryInterface::class)),
            SyncRecordIdMapperService::class => static fn(ContainerInterface $c): SyncRecordIdMapperService
                => new SyncRecordIdMapperService(
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->has(PDO::class) ? $c->get(SyncTopologyRepositoryInterface::class) : null
                ),
            SyncIdentityOwnershipBridgeService::class =>
                static fn(ContainerInterface $c): SyncIdentityOwnershipBridgeService
                    => new SyncIdentityOwnershipBridgeService(
                        $c->get(SyncIdentityOwnershipRepositoryInterface::class),
                        $c->get(HelpdeskUserProvisioningService::class)
                    ),
            HelpdeskUserProvisioningService::class =>
                static fn(ContainerInterface $c): HelpdeskUserProvisioningService
                    => new HelpdeskUserProvisioningService(
                        $c->get(ClusterSyncPeerClientFactory::class)->createForTier(AppTier::from('helpdesk')),
                        $c->get(SyncIdentityMapRepositoryInterface::class),
                        $c->get(SyncEligibilityGuard::class)
                    ),
            SyncChangeJournalService::class => static fn(ContainerInterface $c): SyncChangeJournalService
                => new SyncChangeJournalService(
                    $c->get(SyncChangeJournalRepositoryInterface::class),
                    $c->get(SyncQueueRepositoryInterface::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class)
                ),
            SyncOrchestratorService::class => static function (ContainerInterface $c): SyncOrchestratorService {
                $peerFactory = $c->get(ClusterSyncPeerClientFactory::class);
                return new SyncOrchestratorService(
                    $c->get(SyncProfileRepositoryInterface::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(SyncEligibilityGuard::class),
                    $c->get(SyncPayloadTransformer::class),
                    $peerFactory->createForTier(AppTier::from('crm')),
                    $peerFactory->createForTier(AppTier::from('helpdesk')),
                    $c->has(PDO::class) ? $c->get(SyncIdentityOwnershipBridgeService::class) : null,
                    $c->get(SyncRecordIdMapperService::class),
                    $peerFactory->createOptionalForTier(AppTier::from('shop')),
                    $peerFactory->createOptionalForTier(AppTier::from('panel')),
                    null,
                    $peerFactory
                );
            },
            SyncOrchestratorServiceInterface::class => static fn(
                ContainerInterface $c
            ): SyncOrchestratorServiceInterface => $c->get(SyncOrchestratorService::class),
            ShopOrderSyncTargetHandler::class => static fn(ContainerInterface $c): ShopOrderSyncTargetHandler
                => new ShopOrderSyncTargetHandler($c->get(ShopOrderCrmSyncService::class)),
            ShopNewsletterSyncTargetHandler::class => static fn(ContainerInterface $c): ShopNewsletterSyncTargetHandler
                => new ShopNewsletterSyncTargetHandler($c->get(WorkflowNewsletterSyncService::class)),
            SyncHandlerRegistry::class => static fn(ContainerInterface $c): SyncHandlerRegistry
                => self::buildSyncHandlerRegistry($c),
        ];
    }

    private static function buildSyncHandlerRegistry(ContainerInterface $c): SyncHandlerRegistry
    {
        $handlers = $c->has(PDO::class)
            ? [
                $c->get(ShopOrderSyncTargetHandler::class),
                $c->get(ShopNewsletterSyncTargetHandler::class),
                $c->get(ShopInquirySyncTargetHandler::class),
                $c->get(ShopCartSyncTargetHandler::class),
                $c->get(ShopReviewSyncTargetHandler::class),
                $c->get(ShopErpMirrorSyncTargetHandler::class),
            ]
            : [];
        $ext = $c->has('sync.extension_handlers') ? $c->get('sync.extension_handlers') : null;
        if (is_iterable($ext)) {
            foreach ($ext as $handler) {
                $handlers[] = $handler;
            }
        }

        return new SyncHandlerRegistry($handlers, $c->get(SyncOrchestratorServiceInterface::class));
    }

    /** @return array<string, mixed> */
    private function getPresentationAndWorkerDefinitions(): array
    {
        return array_merge(
            $this->getWorkerAndListenerDefinitions(),
            $this->getControllerAndConsoleDefinitions()
        );
    }

    /** @return array<string, mixed> */
    private function getWorkerAndListenerDefinitions(): array
    {
        return [
            SyncQueueProcessor::class => static fn(ContainerInterface $c): SyncQueueProcessor
                => new SyncQueueProcessor(
                    $c->get(SyncQueueRepositoryInterface::class),
                    $c->get(SyncHandlerRegistry::class),
                    $c->has(PDO::class) ? $c->get(SyncChangeJournalService::class) : null,
                    $c->get(SyncHandlerRegistry::class)
                ),
            SyncQueueWorkerTask::class => static fn(ContainerInterface $c): SyncQueueWorkerTask
                => new SyncQueueWorkerTask(
                    $c->has(PDO::class) ? $c->get(SyncProfileRepositoryInterface::class) : null,
                    $c->has(PDO::class) ? $c->get(SyncQueueRepositoryInterface::class) : null,
                    $c->get(SyncHandlerRegistry::class),
                    $c->has(PDO::class) ? $c->get(SyncChangeJournalService::class) : null,
                    $c->get(SyncHandlerRegistry::class)
                ),
            SyncRecordLifecycleListener::class => static fn(ContainerInterface $c): SyncRecordLifecycleListener
                => new SyncRecordLifecycleListener(
                    $c->get(SyncOrchestratorServiceInterface::class),
                    $c->get(HelpdeskUserProvisioningService::class),
                    $c->get(SyncActorRegistryService::class),
                    $c->has(PDO::class) ? $c->get(ShopOrderCrmSyncService::class) : null,
                    $c->has(PDO::class) ? $c->get(WorkflowNewsletterSyncService::class) : null,
                    $c->get(SyncHandlerRegistry::class),
                    $c->has(PDO::class) ? $c->get(PDO::class) : null
                ),
        ];
    }

    /** @return array<string, mixed> */
    private function getControllerAndConsoleDefinitions(): array
    {
        return [
            SyncApiController::class => static fn(ContainerInterface $c): SyncApiController
                => new SyncApiController(
                    $c->get(SyncOrchestratorServiceInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(ResponseFactoryInterface::class),
                    null,
                    $c->has(PDO::class) ? $c->get(ShopOrderCrmSyncService::class) : null,
                    $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
                    $c->has(PermissionContextFactory::class) ? $c->get(PermissionContextFactory::class) : null,
                    $c->has(PDO::class) ? $c->get(WorkflowNewsletterSyncService::class) : null,
                    $c->has(PDO::class) ? $c->get(SyncProfileRepositoryInterface::class) : null,
                    $c->get(SyncHandlerRegistry::class)
                ),
            SyncRecordConsoleCommand::class => static fn(ContainerInterface $c): SyncRecordConsoleCommand
                => new SyncRecordConsoleCommand($c->get(SyncOrchestratorServiceInterface::class)),
            SyncQueueWorkerConsoleCommand::class => static fn(ContainerInterface $c): SyncQueueWorkerConsoleCommand
                => new SyncQueueWorkerConsoleCommand($c->has(PDO::class) ? $c->get(SyncQueueProcessor::class) : null),
        ];
    }

    /** @return array<string, mixed> */
    public function getExtensions(): array
    {
        return [];
    }
}
