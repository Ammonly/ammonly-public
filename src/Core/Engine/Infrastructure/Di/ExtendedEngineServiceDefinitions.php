<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Di;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiKeyAggregator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\HtmxEngineExtendedActionGateway;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Application\Service\InventorySchemaEngine;
use App\Core\Engine\Application\Service\PostPersistActionRegistry;
use App\Core\Engine\Application\Service\RecordDuplicateDetectorService;
use App\Core\Engine\Application\Service\RecordLifecycleHookRegistry;
use App\Core\Engine\Application\Service\Relation\RelationMmLinkHookRegistry;
use App\Core\Engine\Application\Service\SharedEmailsAutocompleteService;
use App\Core\Engine\Application\Service\UniversalRecordMergeService;
use App\Core\Engine\Domain\Repository\InventoryFieldRepositoryInterface;
use App\Core\Engine\Domain\Repository\InventoryRecordRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Repository\RecordSharedEmailRepositoryInterface;
use App\Core\Engine\Domain\Repository\SharedEmailsAutocompleteRepositoryInterface;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;
use App\Core\Engine\Infrastructure\Repository\SqlInventoryFieldRepository;
use App\Core\Engine\Infrastructure\Repository\SqlInventoryRecordRepository;
use App\Core\Engine\Infrastructure\Repository\SqlRecordSharedEmailRepository;
use App\Core\Engine\Infrastructure\Repository\SqlSharedEmailsAutocompleteRepository;
use App\Core\Engine\Application\Navigation\RecordNavigationService;
use App\Core\Engine\Application\Persistence\ExclusiveDefaultRecordSynchronizer;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Service\HierarchyService;
use App\Core\Engine\Application\Service\RecordFavoriteService;
use App\Core\Engine\Application\Service\RecordPinService;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGateway;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\Process\Application\Service\ProcessAnalyticsQueryService;
use App\Core\RecordWidget\Application\Service\GtdFollowupCadenceService;
use App\Core\RecordWidget\Application\Service\RecordHealthScoreCalculator;
use App\Core\RecordWidget\Application\Service\RecordMentionNoteService;
use App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Sharing\Domain\Repository\SharingFieldPolicyRepositoryInterface;
use App\Core\Sharing\Infrastructure\Repository\SqlSharingFieldPolicyRepository;
use App\Modules\Integrations\Application\Service\EntityRegistryLookupService;
use PDO;
use Psr\Container\ContainerInterface;
use Yiisoft\Cache\CacheInterface;

/**
 * Provides DI container definitions for Engine extended activity, process analytics,
 * entity registry lookup, duplicate detection, and inventory application services.
 *
 * @package App\Core\Engine\Infrastructure\Di
 */
final class ExtendedEngineServiceDefinitions
{
    /**
     * @return array<string, mixed>
     */
    public static function getDefinitions(): array
    {
        return array_merge(
            self::getActivityAndInventoryDefinitions(),
            self::getHookAndCrudSupportDefinitions()
        );
    }

    /** @return array<string, mixed> */
    private static function getActivityAndInventoryDefinitions(): array
    {
        return [
            RecordTimelineAggregatorService::class => static fn(
                PDO $pdo, PermissionGuard $guard,
            ): RecordTimelineAggregatorService => new RecordTimelineAggregatorService($pdo, null, $guard),
            RecordMentionNoteService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): RecordMentionNoteService => new RecordMentionNoteService($pdo, null, $guard),
            RecordHealthScoreCalculator::class => static fn(PDO $pdo): RecordHealthScoreCalculator =>
                new RecordHealthScoreCalculator($pdo),
            GtdFollowupCadenceService::class => static fn(
                PDO $pdo,
                RecordMentionNoteService $noteService,
                PermissionGuard $guard,
            ): GtdFollowupCadenceService => new GtdFollowupCadenceService($pdo, null, $noteService, $guard),
            ProcessAnalyticsQueryService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): ProcessAnalyticsQueryService => new ProcessAnalyticsQueryService($pdo, null, null, $guard),
            EntityRegistryLookupService::class => static fn(PDO $pdo): EntityRegistryLookupService =>
                new EntityRegistryLookupService($pdo),
            RecordDuplicateDetectorService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): RecordDuplicateDetectorService => new RecordDuplicateDetectorService($pdo, $guard),
            UniversalRecordMergeService::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): UniversalRecordMergeService => new UniversalRecordMergeService($pdo, $guard),
            SqlInventoryFieldRepository::class => static fn(PDO $pdo): SqlInventoryFieldRepository =>
                new SqlInventoryFieldRepository($pdo),
            InventoryFieldRepositoryInterface::class =>
                static fn(SqlInventoryFieldRepository $r): InventoryFieldRepositoryInterface => $r,
            SqlInventoryRecordRepository::class => static fn(PDO $pdo): SqlInventoryRecordRepository =>
                new SqlInventoryRecordRepository($pdo),
            InventoryRecordRepositoryInterface::class =>
                static fn(SqlInventoryRecordRepository $r): InventoryRecordRepositoryInterface => $r,
            InventorySchemaEngine::class => static fn(ContainerInterface $c): InventorySchemaEngine =>
                new InventorySchemaEngine(
                    $c->get(PDO::class),
                    $c->has(InstanceContextManagerInterface::class)
                        ? $c->get(InstanceContextManagerInterface::class) : null
                ),
            InventoryApplicationService::class => static fn(
                InventoryFieldRepositoryInterface $repo,
                MetadataRepositoryInterface $meta,
                InventorySchemaEngine $schemaEngine,
                InventoryRecordRepositoryInterface $recRepo,
                PermissionGuard $guard,
                PDO $pdo,
            ): InventoryApplicationService => new InventoryApplicationService(
                $repo,
                $meta,
                $schemaEngine,
                $recRepo,
                $guard,
                $pdo
            ),
            SqlRecordSharedEmailRepository::class => static fn(PDO $pdo): SqlRecordSharedEmailRepository =>
                new SqlRecordSharedEmailRepository($pdo),
            RecordSharedEmailRepositoryInterface::class =>
                static fn(SqlRecordSharedEmailRepository $r): RecordSharedEmailRepositoryInterface => $r,
            SqlSharedEmailsAutocompleteRepository::class => static fn(
                PDO $pdo,
                PermissionGuard $guard,
            ): SqlSharedEmailsAutocompleteRepository =>
                new SqlSharedEmailsAutocompleteRepository($pdo, null, $guard),
            SharedEmailsAutocompleteRepositoryInterface::class =>
                static fn(SqlSharedEmailsAutocompleteRepository $r): SharedEmailsAutocompleteRepositoryInterface => $r,
            SharedEmailsAutocompleteService::class =>
                static fn(SharedEmailsAutocompleteRepositoryInterface $r): SharedEmailsAutocompleteService =>
                    new SharedEmailsAutocompleteService($r),
            SqlSharingFieldPolicyRepository::class => static fn(PDO $pdo): SqlSharingFieldPolicyRepository =>
                new SqlSharingFieldPolicyRepository($pdo),
            SharingFieldPolicyRepositoryInterface::class =>
                static fn(SqlSharingFieldPolicyRepository $r): SharingFieldPolicyRepositoryInterface => $r,
            SharingFieldPolicyService::class => static fn(
                SharingFieldPolicyRepositoryInterface $r,
                ContainerInterface $c,
            ): SharingFieldPolicyService => new SharingFieldPolicyService(
                $r,
                $c->has(MetadataCacheInvalidatorInterface::class)
                    ? $c->get(MetadataCacheInvalidatorInterface::class) : null
            ),
        ];
    }

    /** @return array<string, mixed> */
    private static function getHookAndCrudSupportDefinitions(): array
    {
        return [
            UniversalQueryBuilder::class => static fn(PDO $pdo): UniversalQueryBuilder => new UniversalQueryBuilder(
                $pdo, new RelationResolver($pdo)
            ),
            ExclusiveDefaultRecordSynchronizer::class => static fn(): ExclusiveDefaultRecordSynchronizer =>
                new ExclusiveDefaultRecordSynchronizer(),
            UniversalPersistenceManager::class => static fn(
                PDO $pdo, ?ExclusiveDefaultRecordSynchronizer $sync = null,
            ): UniversalPersistenceManager => new UniversalPersistenceManager($pdo, exclusiveDefaultSync: $sync),
            HierarchyService::class => static fn(PDO $pdo, ?PermissionGuard $guard = null): HierarchyService =>
                new HierarchyService($pdo, null, $guard),
            RecordFavoriteService::class => static fn(PDO $pdo): RecordFavoriteService =>
                new RecordFavoriteService($pdo),
            RecordPinService::class => static fn(PDO $pdo): RecordPinService => new RecordPinService($pdo),
            RecordNavigationService::class => static fn(
                MetadataRepositoryInterface $meta, PermissionGuard $guard,
                UniversalQueryBuilder $qb, CacheInterface $cache,
            ): RecordNavigationService => new RecordNavigationService($meta, $guard, $qb, $cache),
            PostPersistActionRegistry::class => static fn(ContainerInterface $c): PostPersistActionRegistry =>
                self::buildPostPersistActionRegistry($c),
            RelationMmLinkHookRegistry::class => static fn(ContainerInterface $c): RelationMmLinkHookRegistry =>
                self::buildRelationMmLinkHookRegistry($c),
            RecordLifecycleHookRegistry::class => static fn(ContainerInterface $c): RecordLifecycleHookRegistry =>
                self::buildRecordLifecycleHookRegistry($c),
            HtmxEngineExtendedActionGateway::class => static fn(ContainerInterface $c): HtmxEngineExtendedActionGateway
                => self::buildExtendedActionGateway($c),
            ModuleDiKeyAggregator::POST_PERSIST_ACTIONS_KEY      => static fn(): array => [],
            ModuleDiKeyAggregator::RELATION_MM_HOOKS_KEY         => static fn(): array => [],
            ModuleDiKeyAggregator::RECORD_LIFECYCLE_HOOKS_KEY    => static fn(): array => [],
            ModuleDiKeyAggregator::EXTENDED_ACTION_FACTORIES_KEY => static fn(): array => [],
            RemoteInstanceApiClient::class => static fn(): RemoteInstanceApiClient => new RemoteInstanceApiClient(),
            RemoteInstanceEngineGateway::class => static fn(RemoteInstanceApiClient $c): RemoteInstanceEngineGateway =>
                new RemoteInstanceEngineGateway($c),
            RemoteInstanceEngineGatewayInterface::class => static fn(
                RemoteInstanceEngineGateway $g
            ): RemoteInstanceEngineGatewayInterface => $g,
        ];
    }

    private static function buildPostPersistActionRegistry(ContainerInterface $c): PostPersistActionRegistry
    {
        return new PostPersistActionRegistry(
            $c->has(ModuleDiKeyAggregator::POST_PERSIST_ACTIONS_KEY)
                ? (array) $c->get(ModuleDiKeyAggregator::POST_PERSIST_ACTIONS_KEY) : []
        );
    }

    private static function buildRelationMmLinkHookRegistry(ContainerInterface $c): RelationMmLinkHookRegistry
    {
        return new RelationMmLinkHookRegistry(
            $c->has(ModuleDiKeyAggregator::RELATION_MM_HOOKS_KEY)
                ? (array) $c->get(ModuleDiKeyAggregator::RELATION_MM_HOOKS_KEY) : []
        );
    }

    private static function buildRecordLifecycleHookRegistry(ContainerInterface $c): RecordLifecycleHookRegistry
    {
        return new RecordLifecycleHookRegistry(
            metadata: $c->get(MetadataRepositoryInterface::class),
            innerWorkflowEngine: $c->has(WorkflowEngineInterface::class)
                ? $c->get(WorkflowEngineInterface::class) : null,
            permissionGuard: $c->get(PermissionGuard::class),
            initialHooks: $c->has(ModuleDiKeyAggregator::RECORD_LIFECYCLE_HOOKS_KEY)
                ? (array) $c->get(ModuleDiKeyAggregator::RECORD_LIFECYCLE_HOOKS_KEY) : [],
        );
    }

    private static function buildExtendedActionGateway(ContainerInterface $c): HtmxEngineExtendedActionGateway
    {
        return new HtmxEngineExtendedActionGateway(
            $c->has(PDO::class) ? $c->get(PDO::class) : null,
            $c->get(PermissionGuard::class),
            $c->has(ModuleDiKeyAggregator::EXTENDED_ACTION_FACTORIES_KEY)
                ? (array) $c->get(ModuleDiKeyAggregator::EXTENDED_ACTION_FACTORIES_KEY) : []
        );
    }
}
