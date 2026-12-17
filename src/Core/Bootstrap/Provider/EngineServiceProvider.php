<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Engine\Application\Navigation\RecordNavigationService;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\HierarchyService;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Application\Service\RecordFavoriteService;
use App\Core\Engine\Application\Service\RecordPinService;
use App\Core\Engine\Application\Service\RelationMmManager;
use App\Core\Engine\Application\Service\UniversalCrudCollaborators;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Transformer\DefaultTransformersFactory;
use App\Core\Engine\Application\Transformer\UiTypeTransformerPipeline;
use App\Core\Engine\Application\Validator\UniversalValidationEngine;
use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\InventoryRecordRepositoryInterface;
use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;
use App\Core\Engine\Infrastructure\Cache\PersistentMetadataCache;
use App\Core\Engine\Infrastructure\Cache\RequestScopedMetadataCache;
use App\Core\Engine\Infrastructure\Di\ExtendedEngineServiceDefinitions;
use App\Core\Engine\Infrastructure\Repository\SqlAuditRepository;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Api\EntityRegistryAndDuplicateApiController;
use App\Core\Engine\Presentation\Api\ModuleFieldsApiController;
use App\Core\Engine\Presentation\Api\ModuleRelationsApiController;
use App\Core\Engine\Presentation\Api\PicklistValuesApiController;
use App\Core\Engine\Presentation\Api\ProcessAnalyticsApiController;
use App\Core\Engine\Presentation\Api\RecordActivityApiController;
use App\Core\Engine\Presentation\Api\RelationMmApiController;
use App\Core\Engine\Presentation\Web\CentralEngineWebController;
use App\Core\Event\SystemEventDispatcher;
use App\Core\Format\Application\Service\UserNumberFormatService;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGateway;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Core\Instance\Infrastructure\Client\RemoteInstanceApiClient;
use App\Core\ModuleBuilder\Presentation\Web\BuildersHubWebController;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Translation\Presentation\Api\LanguageTranslationsApiController;
use App\Modules\Calendar\Application\Listener\CalendarInvitationRecordListener;
use App\Modules\Calendar\Application\Service\CalendarIcsGenerator;
use App\Modules\Calendar\Application\Service\CalendarInvitationService;
use App\Modules\Calendar\Application\Service\CalendarInvitationServiceInterface;
use App\Modules\Calendar\Application\Service\CalendarRsvpTokenService;
use App\Modules\Calendar\Application\Service\InboundCalendarReplyProcessor;
use App\Modules\Calendar\Presentation\Web\CalendarRsvpWebController;
use App\Modules\Dav\Application\Listener\DavSyncRecordListener;
use App\Modules\Dav\Application\Service\DavQueueDispatcher;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use App\Modules\Map\Application\Service\MapGeocodingService;
use App\Modules\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Di\ServiceProviderInterface;

/** Configures and registers Central Engine domain, persistence, metadata, CRUD, and activity services. */
final class EngineServiceProvider implements ServiceProviderInterface
{
    /** @return array<string, mixed> */
    public function getDefinitions(): array
    {
        return array_merge(
            $this->getPlatformEngineDefinitions(),
            $this->getMetadataDefinitions(),
            $this->getCrudDefinitions(),
            $this->getControllerAndServiceDefinitions(),
            ExtendedEngineServiceDefinitions::getDefinitions()
        );
    }

    /** @return array<string, mixed> */
    private function getPlatformEngineDefinitions(): array
    {
        return [
            SqlAuditRepository::class => static fn(PDO $pdo): SqlAuditRepository => new SqlAuditRepository($pdo),
            AuditRepositoryInterface::class => static fn(SqlAuditRepository $r): AuditRepositoryInterface => $r,
            EngineSettings::class => static fn(PDO $pdo): EngineSettings => new EngineSettings($pdo),
            DavQueueDispatcher::class => static fn(PDO $pdo): DavQueueDispatcher => new DavQueueDispatcher($pdo),
            DavSyncRecordListener::class => static fn(DavQueueDispatcher $d): DavSyncRecordListener =>
                new DavSyncRecordListener($d),
            CalendarIcsGenerator::class => static fn(): CalendarIcsGenerator => new CalendarIcsGenerator(),
            CalendarRsvpTokenService::class => static fn(): CalendarRsvpTokenService => new CalendarRsvpTokenService(),
            CalendarInvitationService::class => static fn(ContainerInterface $c): CalendarInvitationService =>
                new CalendarInvitationService(
                    $c->get(CalendarIcsGenerator::class),
                    $c->get(CalendarRsvpTokenService::class),
                    $c->get(TwigEnvironment::class),
                    $c->get(MailRepositoryInterface::class),
                    $c->get(PDO::class)
                ),
            CalendarInvitationServiceInterface::class =>
                static fn(CalendarInvitationService $s): CalendarInvitationServiceInterface => $s,
            CalendarInvitationRecordListener::class =>
                static fn(CalendarInvitationServiceInterface $s): CalendarInvitationRecordListener
                    => new CalendarInvitationRecordListener($s),
            InboundCalendarReplyProcessor::class =>
                static fn(CalendarInvitationServiceInterface $s, PDO $pdo): InboundCalendarReplyProcessor
                    => new InboundCalendarReplyProcessor($s, $pdo),
            CalendarRsvpWebController::class => static fn(
                Psr17Factory $psr17,
                CalendarRsvpTokenService $tokenService,
                CalendarInvitationServiceInterface $invitationService,
                CalendarIcsGenerator $icsGenerator,
                TwigEnvironment $twig
            ): CalendarRsvpWebController => new CalendarRsvpWebController(
                $psr17,
                $tokenService,
                $invitationService,
                $icsGenerator,
                $twig
            ),
            BuildersHubWebController::class => static fn(
                Psr17Factory $psr17,
                ?PermissionGuard $guard = null
            ): BuildersHubWebController => new BuildersHubWebController($psr17, $guard),
            SystemEventDispatcher::class => static fn(
                ContainerInterface $c,
                SqlAuditRepository $audit,
                EngineSettings $settings,
                DavSyncRecordListener $davListener,
                CalendarInvitationRecordListener $calendarListener,
                ?PDO $pdo = null
            ): SystemEventDispatcher => SystemEventDispatcher::createWithRegistry(
                $audit,
                $settings,
                [
                    $davListener,
                    $c->has(\App\Modules\Automation\Application\Listener\WorkflowRecordLifecycleListener::class)
                        ? $c->get(\App\Modules\Automation\Application\Listener\WorkflowRecordLifecycleListener::class)
                        : null,
                    $calendarListener,
                    $c->has(\App\Core\Sync\Application\Listener\SyncRecordLifecycleListener::class)
                        ? $c->get(\App\Core\Sync\Application\Listener\SyncRecordLifecycleListener::class)
                        : null,
                ],
                $pdo !== null
                    ? new \App\Modules\User\Infrastructure\Listener\UserSessionRevocationListener(
                        new \App\Modules\User\Infrastructure\Repository\SqlUserSessionRepository($pdo)
                    )
                    : null,
                $c->has(\App\Core\Event\RecordEventListenerRegistry::class)
                    ? $c->get(\App\Core\Event\RecordEventListenerRegistry::class)
                    : null
            ),
            EventDispatcherInterface::class => static fn(SystemEventDispatcher $d): EventDispatcherInterface => $d,
        ];
    }

    /** @return array<string, mixed> */
    private function getMetadataDefinitions(): array
    {
        return [
            SqlMetadataRepository::class => static fn(ContainerInterface $c): SqlMetadataRepository =>
                new SqlMetadataRepository(
                    $c->get(PDO::class),
                    guard: $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null
                ),
            PersistentMetadataCache::class => static fn(ContainerInterface $c): PersistentMetadataCache =>
                new PersistentMetadataCache(
                    $c->get(SqlMetadataRepository::class),
                    $c->get(CacheInterface::class),
                    3600
                ),
            MetadataCacheInvalidatorInterface::class => static fn(
                ContainerInterface $c
            ): MetadataCacheInvalidatorInterface => $c->get(PersistentMetadataCache::class),
            MetadataRepositoryInterface::class => static fn(ContainerInterface $c): MetadataRepositoryInterface =>
                new RequestScopedMetadataCache($c->get(PersistentMetadataCache::class)),
            UserNumberFormatService::class => static function (ContainerInterface $c): UserNumberFormatService {
                $user = $c->has(\Yiisoft\User\CurrentUser::class) ? $c->get(\Yiisoft\User\CurrentUser::class) : null;
                $session = $c->has(\Yiisoft\Session\SessionInterface::class)
                    ? $c->get(\Yiisoft\Session\SessionInterface::class) : null;
                $pdo = $c->has(PDO::class) ? $c->get(PDO::class) : null;

                return new UserNumberFormatService($user, $session, $pdo);
            },
            UiTypeTransformerPipeline::class => static function (ContainerInterface $c): UiTypeTransformerPipeline {
                $formatService = $c->has(UserNumberFormatService::class)
                    ? $c->get(UserNumberFormatService::class) : null;
                $extra = $c->has('engine.custom_uitype_transformers')
                    ? $c->get('engine.custom_uitype_transformers') : [];

                return DefaultTransformersFactory::createPipeline(
                    $formatService,
                    is_iterable($extra) ? $extra : []
                );
            },
            SqlPrefixRepository::class => static fn(PDO $pdo): SqlPrefixRepository => new SqlPrefixRepository($pdo),
            PrefixGeneratorService::class => static fn(
                SqlPrefixRepository $r,
                ?\App\Core\Concurrency\Application\Service\DistributedLockService $lock = null
            ): PrefixGeneratorService => new PrefixGeneratorService($r, $lock),
        ];
    }

    /** @return array<string, mixed> */
    private function getCrudDefinitions(): array
    {
        return [
            UniversalQueryBuilder::class => static fn(PDO $pdo): UniversalQueryBuilder => new UniversalQueryBuilder(
                $pdo,
                new RelationResolver($pdo)
            ),
            \App\Core\Engine\Application\Persistence\ExclusiveDefaultRecordSynchronizer::class =>
                static fn(): \App\Core\Engine\Application\Persistence\ExclusiveDefaultRecordSynchronizer =>
                    new \App\Core\Engine\Application\Persistence\ExclusiveDefaultRecordSynchronizer(),
            UniversalPersistenceManager::class => static fn(
                PDO $pdo,
                ?\App\Core\Engine\Application\Persistence\ExclusiveDefaultRecordSynchronizer $sync = null
            ): UniversalPersistenceManager => new UniversalPersistenceManager(
                $pdo,
                exclusiveDefaultSync: $sync
            ),
            PermissionGuard::class => static fn(ContainerInterface $c): PermissionGuard => new PermissionGuard(
                accessRepo: $c->has(AccessRepositoryInterface::class)
                    ? $c->get(AccessRepositoryInterface::class) : null,
                profileRepo: $c->has(ProfilePermissionRepositoryInterface::class)
                    ? $c->get(ProfilePermissionRepositoryInterface::class) : null,
                sharingPolicyService: $c->has(PDO::class)
                    ? \App\Core\Sharing\Application\Service\SharingFieldPolicyService::fromPdo($c->get(PDO::class))
                    : null,
            ),
            UniversalValidationEngine::class => static fn(PDO $pdo): UniversalValidationEngine =>
                new UniversalValidationEngine($pdo),
            HierarchyService::class => static fn(PDO $pdo, ?PermissionGuard $guard = null): HierarchyService =>
                new HierarchyService($pdo, null, $guard),
            RecordFavoriteService::class => static fn(PDO $pdo): RecordFavoriteService =>
                new RecordFavoriteService($pdo),
            RecordPinService::class => static fn(PDO $pdo): RecordPinService => new RecordPinService($pdo),
            RecordNavigationService::class => static fn(
                MetadataRepositoryInterface $meta,
                PermissionGuard $guard,
                UniversalQueryBuilder $qb,
                CacheInterface $cache
            ): RecordNavigationService => new RecordNavigationService($meta, $guard, $qb, $cache),
            UniversalCrudService::class => static function (ContainerInterface $c): UniversalCrudService {
                $collaborators = new UniversalCrudCollaborators(
                    $c->get(EventDispatcherInterface::class),
                    $c->get(RecordNavigationService::class),
                    $c->get(AuditRepositoryInterface::class),
                    $c->get(DynamicDataProviderRegistry::class),
                    $c->get(PrefixGeneratorService::class),
                    $c->has(WorkflowEngineInterface::class) ? $c->get(WorkflowEngineInterface::class) : null
                );
                if ($c->has(MapGeocodingService::class)) {
                    $collaborators = $collaborators->withGeocodingService($c->get(MapGeocodingService::class));
                }
                if ($c->has(ProfilePermissionRepositoryInterface::class)) {
                    $collaborators = $collaborators->withProfileRepo(
                        $c->get(ProfilePermissionRepositoryInterface::class)
                    );
                }

                return new UniversalCrudService(
                    $c->get(MetadataRepositoryInterface::class), $c->get(PermissionGuard::class),
                    $c->get(UniversalQueryBuilder::class), $c->get(UniversalPersistenceManager::class),
                    $c->get(UiTypeTransformerPipeline::class), $c->get(UniversalValidationEngine::class),
                    $collaborators
                );
            },
            RemoteInstanceApiClient::class => static fn(): RemoteInstanceApiClient => new RemoteInstanceApiClient(),
            RemoteInstanceEngineGateway::class => static fn(RemoteInstanceApiClient $c): RemoteInstanceEngineGateway =>
                new RemoteInstanceEngineGateway($c),
            RemoteInstanceEngineGatewayInterface::class => static fn(
                RemoteInstanceEngineGateway $g
            ): RemoteInstanceEngineGatewayInterface => $g,
        ];
    }

    /** @return array<string, mixed> */
    private function getControllerAndServiceDefinitions(): array
    {
        return [
            CentralEngineApiController::class => static fn(ContainerInterface $c): CentralEngineApiController =>
                new CentralEngineApiController(
                    $c->get(UniversalCrudService::class), $c->get(Psr17Factory::class),
                    $c->has(InstanceContextManagerInterface::class)
                        ? $c->get(InstanceContextManagerInterface::class) : null,
                    $c->has(RemoteInstanceEngineGateway::class) ? $c->get(RemoteInstanceEngineGateway::class) : null,
                    $c->get(HierarchyService::class), null, null, $c->get(PDO::class), null,
                    $c->get(RelationMmManager::class), $c->get(RecordFavoriteService::class),
                    $c->get(RecordPinService::class)
                ),
            PicklistValuesApiController::class => static fn(
                PDO $pdo, Psr17Factory $psr17, ?PermissionGuard $guard = null
            ): PicklistValuesApiController => new PicklistValuesApiController(
                repoOrPdo: $pdo, psr17: $psr17, permissionGuard: $guard
            ),
            LanguageTranslationsApiController::class => static fn(
                PDO $pdo, Psr17Factory $psr17, Aliases $aliases, ?PermissionGuard $guard = null
            ): LanguageTranslationsApiController => new LanguageTranslationsApiController(
                responseFactory: $psr17, queryServiceOrPdo: $pdo,
                cacheDir: (new TierStoragePathResolver())->getTranslationsCachePath($aliases->get('@root')),
                permissionGuard: $guard
            ),
            ModuleFieldsApiController::class => static fn(
                PDO $pdo, Psr17Factory $psr17, MetadataRepositoryInterface $meta, ?PermissionGuard $guard = null
            ): ModuleFieldsApiController => new ModuleFieldsApiController(
                repoOrPdo: $pdo, psr17: $psr17, metadataRepo: $meta, permissionGuard: $guard
            ),
            ModuleRelationsApiController::class => static fn(
                PDO $pdo, Psr17Factory $psr17, MetadataRepositoryInterface $meta, ?PermissionGuard $guard = null
            ): ModuleRelationsApiController => new ModuleRelationsApiController(
                repoOrPdo: $pdo, psr17: $psr17, metadataRepo: $meta, permissionGuard: $guard
            ),
            RelationMmManager::class => static fn(MetadataRepositoryInterface $meta, PDO $pdo): RelationMmManager =>
                new RelationMmManager($meta, $pdo),
            RelationMmApiController::class => static fn(
                RelationMmManager $mgr, TwigEnvironment $twig, Psr17Factory $psr17, ?PermissionGuard $guard = null
            ): RelationMmApiController => new RelationMmApiController($mgr, $twig, $psr17, $guard),
            CentralEngineWebController::class => static fn(
                TwigEnvironment $twig, Psr17Factory $psr17, CentralEngineApiController $api,
                ?\Yiisoft\Session\SessionInterface $session = null
            ): CentralEngineWebController => new CentralEngineWebController($twig, $psr17, $api, $session),
            RecordActivityApiController::class => static fn(ContainerInterface $c): RecordActivityApiController =>
                new RecordActivityApiController(
                    $c->get(\App\Core\RecordWidget\Application\Service\RecordTimelineAggregatorService::class),
                    $c->get(\App\Core\RecordWidget\Application\Service\RecordMentionNoteService::class),
                    $c->get(\App\Core\RecordWidget\Application\Service\RecordHealthScoreCalculator::class),
                    $c->get(\App\Core\RecordWidget\Application\Service\GtdFollowupCadenceService::class),
                    $c->get(Psr17Factory::class),
                    $c->get(PermissionGuard::class)
                ),
            ProcessAnalyticsApiController::class => static fn(ContainerInterface $c): ProcessAnalyticsApiController =>
                new ProcessAnalyticsApiController(
                    $c->get(\App\Core\Process\Application\Service\ProcessAnalyticsQueryService::class),
                    $c->get(Psr17Factory::class),
                    $c->get(PermissionGuard::class)
                ),
            EntityRegistryAndDuplicateApiController::class => static fn(
                ContainerInterface $c
            ): EntityRegistryAndDuplicateApiController => new EntityRegistryAndDuplicateApiController(
                $c->get(\App\Modules\Integrations\Application\Service\EntityRegistryLookupService::class),
                $c->get(\App\Core\Engine\Application\Service\RecordDuplicateDetectorService::class),
                $c->get(\App\Core\Engine\Application\Service\UniversalRecordMergeService::class),
                $c->get(Psr17Factory::class),
                $c->get(PermissionGuard::class)
            ),
        ];
    }

    /** @return array<string, mixed> */
    public function getExtensions(): array
    {
        return [];
    }
}
