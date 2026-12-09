<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Handler\ShopCartSyncTargetHandler;
use App\Core\Sync\Application\Handler\ShopErpMirrorSyncTargetHandler;
use App\Core\Sync\Application\Handler\ShopInquirySyncTargetHandler;
use App\Core\Sync\Application\Handler\ShopReviewSyncTargetHandler;
use App\Core\Sync\Application\Service\CrmIdentityResolverService;
use App\Core\Sync\Application\Service\ShopCartCrmSyncService;
use App\Core\Sync\Application\Service\ShopErpMirrorSyncService;
use App\Core\Sync\Application\Service\ShopInquiryCrmSyncService;
use App\Core\Sync\Application\Service\ShopReviewCrmSyncService;
use App\Core\Sync\Application\Service\ShopSalesSyncAuditRecorder;
use App\Core\Sync\Application\Service\ShopToCrmSyncOutboxWorker;
use App\Core\Sync\Application\Task\ReconcileShopCartsAndInquiriesTask;
use App\Core\Sync\Domain\Repository\DeclarativeSyncCatalogReaderInterface;
use App\Core\Sync\Domain\Repository\ShopSyncOutboxRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Service\ShopCartCrmPayloadBuilder;
use App\Core\Sync\Domain\Service\ShopInquiryCrmPayloadBuilder;
use App\Core\Sync\Domain\Service\ShopReviewCrmPayloadBuilder;
use App\Core\Sync\Infrastructure\Repository\SqlDeclarativeSyncProfileReader;
use App\Core\Sync\Infrastructure\Repository\SqlShopCartSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlShopCustomerSyncHelper;
use App\Core\Sync\Infrastructure\Repository\SqlShopInquirySyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlShopReviewSyncRepository;
use App\Core\Sync\Infrastructure\Repository\SqlShopSalesSyncSchemaInspector;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Modular DI definitions for Shop <-> CRM Inquiries, Carts, and Outbox Worker services.
 */
final class ShopSalesSyncDefinitions
{
    /** @return array<string, mixed> */
    public static function getDefinitions(): array
    {
        return [
            SqlShopSalesSyncSchemaInspector::class => static fn(ContainerInterface $c): SqlShopSalesSyncSchemaInspector
                => new SqlShopSalesSyncSchemaInspector(
                    $c->get(PDO::class),
                    $c->get(SqlShopCustomerSyncHelper::class)
                ),
            ShopSalesSyncAuditRecorder::class => static fn(ContainerInterface $c): ShopSalesSyncAuditRecorder
                => new ShopSalesSyncAuditRecorder(
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class)
                ),
            DeclarativeSyncCatalogReaderInterface::class =>
                static fn(ContainerInterface $c): DeclarativeSyncCatalogReaderInterface
                    => new SqlDeclarativeSyncProfileReader($c->has(PDO::class) ? $c->get(PDO::class) : null),
            ShopInquiryCrmPayloadBuilder::class => static fn(ContainerInterface $c): ShopInquiryCrmPayloadBuilder
                => new ShopInquiryCrmPayloadBuilder($c->get(DeclarativeSyncCatalogReaderInterface::class)),
            ShopCartCrmPayloadBuilder::class => static fn(ContainerInterface $c): ShopCartCrmPayloadBuilder
                => new ShopCartCrmPayloadBuilder($c->get(DeclarativeSyncCatalogReaderInterface::class)),
            ShopReviewCrmPayloadBuilder::class => static fn(): ShopReviewCrmPayloadBuilder
                => new ShopReviewCrmPayloadBuilder(),
            SqlShopInquirySyncRepository::class => static fn(ContainerInterface $c): SqlShopInquirySyncRepository
                => new SqlShopInquirySyncRepository(
                    $c->get(PDO::class),
                    $c->get(SqlShopSalesSyncSchemaInspector::class)
                ),
            SqlShopCartSyncRepository::class => static fn(ContainerInterface $c): SqlShopCartSyncRepository
                => new SqlShopCartSyncRepository(
                    $c->get(PDO::class),
                    $c->get(SqlShopSalesSyncSchemaInspector::class)
                ),
            SqlShopReviewSyncRepository::class => static fn(ContainerInterface $c): SqlShopReviewSyncRepository
                => new SqlShopReviewSyncRepository(
                    $c->get(PDO::class),
                    $c->get(SqlShopSalesSyncSchemaInspector::class)
                ),
            ShopInquiryCrmSyncService::class => static fn(ContainerInterface $c): ShopInquiryCrmSyncService
                => new ShopInquiryCrmSyncService(
                    $c->get(SqlShopInquirySyncRepository::class),
                    $c->get(SqlShopSalesSyncSchemaInspector::class),
                    $c->get(CrmIdentityResolverService::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(ShopSalesSyncAuditRecorder::class),
                    $c->get(ShopInquiryCrmPayloadBuilder::class),
                    self::opt($c, \App\Core\Sync\Application\Service\SyncOwnershipResolverService::class)
                ),
            ShopCartCrmSyncService::class => static fn(ContainerInterface $c): ShopCartCrmSyncService
                => new ShopCartCrmSyncService(
                    $c->get(SqlShopCartSyncRepository::class),
                    $c->get(SqlShopSalesSyncSchemaInspector::class),
                    $c->get(CrmIdentityResolverService::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(ShopSalesSyncAuditRecorder::class),
                    $c->get(ShopCartCrmPayloadBuilder::class),
                    self::opt($c, \App\Core\Sync\Application\Service\SyncOwnershipResolverService::class)
                ),
            ShopInquirySyncTargetHandler::class => static fn(ContainerInterface $c): ShopInquirySyncTargetHandler
                => new ShopInquirySyncTargetHandler($c->get(ShopInquiryCrmSyncService::class)),
            ShopCartSyncTargetHandler::class => static fn(ContainerInterface $c): ShopCartSyncTargetHandler
                => new ShopCartSyncTargetHandler($c->get(ShopCartCrmSyncService::class)),
            ShopReviewCrmSyncService::class => static fn(ContainerInterface $c): ShopReviewCrmSyncService
                => new ShopReviewCrmSyncService(
                    $c->get(SqlShopReviewSyncRepository::class),
                    $c->get(SqlShopSalesSyncSchemaInspector::class),
                    $c->get(CrmIdentityResolverService::class),
                    $c->get(SyncIdentityMapRepositoryInterface::class),
                    $c->get(SyncAuditRepositoryInterface::class),
                    $c->get(ShopSalesSyncAuditRecorder::class),
                    $c->get(ShopReviewCrmPayloadBuilder::class),
                    self::opt($c, \App\Core\Sync\Application\Service\SyncOwnershipResolverService::class)
                ),
            ShopReviewSyncTargetHandler::class => static fn(ContainerInterface $c): ShopReviewSyncTargetHandler
                => new ShopReviewSyncTargetHandler($c->get(ShopReviewCrmSyncService::class)),
            ShopErpMirrorSyncService::class => static fn(ContainerInterface $c): ShopErpMirrorSyncService
                => ShopErpMirrorSyncService::createFromPdo($c->get(PDO::class)),
            ShopErpMirrorSyncTargetHandler::class => static fn(ContainerInterface $c): ShopErpMirrorSyncTargetHandler
                => new ShopErpMirrorSyncTargetHandler($c->get(ShopErpMirrorSyncService::class)),
            ShopToCrmSyncOutboxWorker::class => static fn(ContainerInterface $c): ShopToCrmSyncOutboxWorker
                => self::createOutboxWorker($c),
            ReconcileShopCartsAndInquiriesTask::class =>
                static fn(ContainerInterface $c): ReconcileShopCartsAndInquiriesTask
                    => self::createReconcileTask($c),
        ];
    }

    private static function opt(ContainerInterface $c, string $id): mixed
    {
        return $c->has($id) ? $c->get($id) : null;
    }

    private static function createOutboxWorker(ContainerInterface $c): ShopToCrmSyncOutboxWorker
    {
        return new ShopToCrmSyncOutboxWorker(
            $c->get(ShopSyncOutboxRepositoryInterface::class),
            $c->get(ShopInquiryCrmSyncService::class),
            $c->get(ShopCartCrmSyncService::class),
            self::opt($c, \App\Core\Sync\Application\Service\SyncHandlerRegistry::class),
            $c->get(ShopErpMirrorSyncService::class),
            self::opt($c, \App\Core\Sync\Application\Service\ShopOrderCrmSyncService::class),
            self::opt($c, PDO::class),
            self::opt($c, \App\Core\Sync\Application\Service\WorkflowNewsletterSyncService::class)
        );
    }

    private static function createReconcileTask(ContainerInterface $c): ReconcileShopCartsAndInquiriesTask
    {
        $hasPdo = $c->has(PDO::class);

        return new ReconcileShopCartsAndInquiriesTask(
            $hasPdo ? $c->get(ShopToCrmSyncOutboxWorker::class) : null,
            $hasPdo ? $c->get(ShopCartCrmSyncService::class) : null,
            $hasPdo ? $c->get(ShopInquiryCrmSyncService::class) : null,
            self::opt($c, \App\Core\Tier\Domain\Model\AppTier::class),
            $hasPdo ? $c->get(ShopErpMirrorSyncService::class) : null,
            $hasPdo ? $c->get(PDO::class) : null
        );
    }
}
