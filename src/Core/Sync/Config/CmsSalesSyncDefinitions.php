<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Sync\Application\Handler\CmsCartSyncTargetHandler;
use App\Core\Sync\Application\Handler\CmsErpMirrorSyncTargetHandler;
use App\Core\Sync\Application\Handler\CmsInquirySyncTargetHandler;
use App\Core\Sync\Application\Handler\CmsReviewSyncTargetHandler;
use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;
use App\Core\Sync\Application\Service\CmsCartWorkspaceSyncService;
use App\Core\Sync\Application\Service\CmsErpMirrorSyncService;
use App\Core\Sync\Application\Service\CmsInquiryWorkspaceSyncService;
use App\Core\Sync\Application\Service\CmsReviewWorkspaceSyncService;
use App\Core\Sync\Application\Service\CmsSalesSyncAuditRecorder;
use App\Core\Sync\Application\Task\ReconcileCmsCartsAndInquiriesTask;
use App\Core\Sync\Domain\Repository\CmsCartSyncRepositoryInterface;
use App\Core\Sync\Domain\Repository\CmsInquirySyncRepositoryInterface;
use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\CmsCartWorkspacePayloadBuilder;
use App\Core\Sync\Domain\Service\CmsInquiryWorkspacePayloadBuilder;
use App\Core\Sync\Domain\Service\CmsReviewWorkspacePayloadBuilder;
use App\Core\Sync\Infrastructure\Client\ClusterSyncPeerClientFactory;
use App\Core\Sync\Infrastructure\Repository\HttpCmsCartSyncRepository;
use App\Core\Sync\Infrastructure\Repository\HttpCmsInquirySyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCartSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCmsCustomerSyncHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCmsInquirySyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCmsReviewSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlCmsSalesSyncSchemaInspector;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Modular DI definitions for Shop <-> CRM Inquiries, Carts, and Outbox Worker services.
 */
final class CmsSalesSyncDefinitions
{
    /** @return array<string, mixed> */
    public static function getDefinitions(): array
    {
        return [
            SqlCmsSalesSyncSchemaInspector::class => static fn(ContainerInterface $c): SqlCmsSalesSyncSchemaInspector
                => new SqlCmsSalesSyncSchemaInspector(
                    $c->get(PDO::class),
                    $c->get(SqlCmsCustomerSyncHelper::class)
                ),
            CmsSalesSyncAuditRecorder::class => static fn(ContainerInterface $c): CmsSalesSyncAuditRecorder
                => new CmsSalesSyncAuditRecorder(
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class)
                ),
            DeclarativeSyncCatalogReaderInterface::class =>
                static fn(ContainerInterface $c): DeclarativeSyncCatalogReaderInterface
                    => new SqlDeclarativeSyncProfileReader($c->has(PDO::class) ? $c->get(PDO::class) : null),
            CmsInquiryWorkspacePayloadBuilder::class =>
                static fn(ContainerInterface $c): CmsInquiryWorkspacePayloadBuilder
                    => new CmsInquiryWorkspacePayloadBuilder($c->get(DeclarativeSyncCatalogReaderInterface::class)),
            CmsCartWorkspacePayloadBuilder::class => static fn(ContainerInterface $c): CmsCartWorkspacePayloadBuilder
                => new CmsCartWorkspacePayloadBuilder($c->get(DeclarativeSyncCatalogReaderInterface::class)),
            CmsReviewWorkspacePayloadBuilder::class => static fn(): CmsReviewWorkspacePayloadBuilder
                => new CmsReviewWorkspacePayloadBuilder(),
            SqlCmsInquirySyncRepository::class => static fn(ContainerInterface $c): SqlCmsInquirySyncRepository
                => new SqlCmsInquirySyncRepository(
                    $c->get(PDO::class),
                    $c->get(SqlCmsSalesSyncSchemaInspector::class)
                ),
            CmsInquirySyncRepositoryInterface::class =>
                static fn(ContainerInterface $c): CmsInquirySyncRepositoryInterface => self::buildInquiryRepo($c),
            SqlCmsCartSyncRepository::class => static fn(ContainerInterface $c): SqlCmsCartSyncRepository
                => new SqlCmsCartSyncRepository(
                    $c->get(PDO::class),
                    $c->get(SqlCmsSalesSyncSchemaInspector::class)
                ),
            CmsCartSyncRepositoryInterface::class =>
                static fn(ContainerInterface $c): CmsCartSyncRepositoryInterface => self::buildCartRepo($c),
            SqlCmsReviewSyncRepository::class => static fn(ContainerInterface $c): SqlCmsReviewSyncRepository
                => new SqlCmsReviewSyncRepository(
                    $c->get(PDO::class),
                    $c->get(SqlCmsSalesSyncSchemaInspector::class)
                ),
            CmsInquiryWorkspaceSyncService::class => static fn(ContainerInterface $c): CmsInquiryWorkspaceSyncService
                => new CmsInquiryWorkspaceSyncService(
                    $c->get(CmsInquirySyncRepositoryInterface::class),
                    $c->get(SqlCmsSalesSyncSchemaInspector::class),
                    $c->get(WorkspaceIdentityResolverService::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(CmsSalesSyncAuditRecorder::class),
                    $c->get(CmsInquiryWorkspacePayloadBuilder::class),
                    self::opt($c, \App\Core\Sync\Application\Service\SyncOwnershipResolverService::class)
                ),
            CmsCartWorkspaceSyncService::class => static fn(ContainerInterface $c): CmsCartWorkspaceSyncService
                => new CmsCartWorkspaceSyncService(
                    $c->get(CmsCartSyncRepositoryInterface::class),
                    $c->get(SqlCmsSalesSyncSchemaInspector::class),
                    $c->get(WorkspaceIdentityResolverService::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(CmsSalesSyncAuditRecorder::class),
                    $c->get(CmsCartWorkspacePayloadBuilder::class),
                    self::opt($c, \App\Core\Sync\Application\Service\SyncOwnershipResolverService::class)
                ),
            CmsInquirySyncTargetHandler::class => static fn(ContainerInterface $c): CmsInquirySyncTargetHandler
                => new CmsInquirySyncTargetHandler($c->get(CmsInquiryWorkspaceSyncService::class)),
            CmsCartSyncTargetHandler::class => static fn(ContainerInterface $c): CmsCartSyncTargetHandler
                => new CmsCartSyncTargetHandler($c->get(CmsCartWorkspaceSyncService::class)),
            CmsReviewWorkspaceSyncService::class => static fn(ContainerInterface $c): CmsReviewWorkspaceSyncService
                => new CmsReviewWorkspaceSyncService(
                    $c->get(SqlCmsReviewSyncRepository::class),
                    $c->get(SqlCmsSalesSyncSchemaInspector::class),
                    $c->get(WorkspaceIdentityResolverService::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(CmsSalesSyncAuditRecorder::class),
                    $c->get(CmsReviewWorkspacePayloadBuilder::class),
                    self::opt($c, \App\Core\Sync\Application\Service\SyncOwnershipResolverService::class)
                ),
            CmsReviewSyncTargetHandler::class => static fn(ContainerInterface $c): CmsReviewSyncTargetHandler
                => new CmsReviewSyncTargetHandler($c->get(CmsReviewWorkspaceSyncService::class)),
            CmsErpMirrorSyncService::class => static fn(ContainerInterface $c): CmsErpMirrorSyncService
                => CmsErpMirrorSyncService::createFromPdo($c->get(PDO::class)),
            CmsErpMirrorSyncTargetHandler::class => static fn(ContainerInterface $c): CmsErpMirrorSyncTargetHandler
                => new CmsErpMirrorSyncTargetHandler($c->get(CmsErpMirrorSyncService::class)),
            ReconcileCmsCartsAndInquiriesTask::class =>
                static fn(ContainerInterface $c): ReconcileCmsCartsAndInquiriesTask
                    => self::createReconcileTask($c),
        ];
    }

    private static function opt(ContainerInterface $c, string $id): mixed
    {
        return $c->has($id) ? $c->get($id) : null;
    }

    private static function buildInquiryRepo(ContainerInterface $c): CmsInquirySyncRepositoryInterface
    {
        [$wsClient, $cmsClient] = self::resolveSystemClients($c);

        return new HttpCmsInquirySyncRepository(
            $c->get(SqlCmsInquirySyncRepository::class),
            $wsClient,
            $cmsClient,
            $c->has(PDO::class) ? $c->get(SyncIdentityMapRepositoryInterface::class) : null
        );
    }

    private static function buildCartRepo(ContainerInterface $c): CmsCartSyncRepositoryInterface
    {
        [$wsClient, $cmsClient] = self::resolveSystemClients($c);

        return new HttpCmsCartSyncRepository(
            $c->get(SqlCmsCartSyncRepository::class),
            $wsClient,
            $cmsClient,
            $c->has(PDO::class) ? $c->get(SyncIdentityMapRepositoryInterface::class) : null
        );
    }

    /** @return array{0: ?TierApiClientInterface, 1: ?TierApiClientInterface} */
    private static function resolveSystemClients(ContainerInterface $c): array
    {
        $sys = self::opt($c, TierApiClientInterface::class);
        if (!$sys instanceof TierApiClientInterface) {
            return [null, null];
        }
        $peerFactory = $c->has(ClusterSyncPeerClientFactory::class)
            ? $c->get(ClusterSyncPeerClientFactory::class)
            : new ClusterSyncPeerClientFactory();
        [$wsUrl] = $peerFactory->resolveEndpointAndToken(\App\Core\Tier\Domain\Model\AppTier::workspace());
        [$cmsUrl] = $peerFactory->resolveEndpointAndToken(\App\Core\Tier\Domain\Model\AppTier::cms());

        return [$wsUrl !== '' ? $sys : null, $cmsUrl !== '' ? $sys : null];
    }


    private static function createReconcileTask(ContainerInterface $c): ReconcileCmsCartsAndInquiriesTask
    {
        $hasPdo = $c->has(PDO::class);

        return new ReconcileCmsCartsAndInquiriesTask(
            self::opt($c, \App\Core\Sync\Application\Service\OneWayPanelSyncHubService::class),
            $hasPdo ? $c->get(CmsCartWorkspaceSyncService::class) : null,
            $hasPdo ? $c->get(CmsInquiryWorkspaceSyncService::class) : null,
            self::opt($c, \App\Core\Tier\Domain\Model\AppTier::class),
            $hasPdo ? $c->get(CmsErpMirrorSyncService::class) : null,
            $hasPdo ? $c->get(PDO::class) : null
        );
    }
}
