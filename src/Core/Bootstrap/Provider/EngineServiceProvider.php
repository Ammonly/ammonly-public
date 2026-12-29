<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\DataExchange\Domain\Service\UiTypeImportValidator;
use App\Core\Engine\Application\Navigation\RecordNavigationService;
use App\Core\Engine\Application\Persistence\{ExclusiveDefaultRecordSynchronizer, UniversalPersistenceManager};
use App\Core\Engine\Application\Query\{RelationResolver, UniversalQueryBuilder};
use App\Core\Engine\Application\Registry\{UiTypeRegistry, UiTypeRegistryFactory};
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\{
    CrudPostPersistHookDispatcher, HierarchyService, HtmxEngineExtendedActionGateway,
    PostPersistActionRegistry, PrefixGeneratorService, RecordFavoriteService,
    RecordLifecycleHookRegistry, RecordPinService, RelationMmManager,
    UniversalCrudCollaborators, UniversalCrudService, UniversalCrudSubcomponents,
};
use App\Core\Engine\Application\Service\Relation\{RelationMmLinkHookRegistry, RelationMmQueryResolver};
use App\Core\Engine\Application\Transformer\{DefaultTransformersFactory, UiTypeTransformerPipeline};
use App\Core\Engine\Application\Validator\{UiTypeValidator, UniversalValidationEngine};
use App\Core\Engine\Domain\DataSource\DynamicDataProviderRegistry;
use App\Core\Engine\Domain\Repository\{
    AuditRepositoryInterface, MetadataCacheInvalidatorInterface, MetadataRepositoryInterface,
};
use App\Core\Engine\Infrastructure\Cache\{PersistentMetadataCache, RequestScopedMetadataCache};
use App\Core\Engine\Infrastructure\Di\ExtendedEngineServiceDefinitions;
use App\Core\Engine\Infrastructure\Repository\{SqlAuditRepository, SqlMetadataRepository, SqlPrefixRepository};
use App\Core\Engine\Infrastructure\Settings\EngineSettings;
use App\Core\Engine\Presentation\Api\{
    CentralEngineApiController, EntityRegistryAndDuplicateApiController, ModuleFieldsApiController,
    ModuleRelationsApiController, PicklistValuesApiController, ProcessAnalyticsApiController,
    RecordActivityApiController, RelationMmApiController,
};
use App\Core\Engine\Presentation\Web\CentralEngineWebController;
use App\Core\Event\SystemEventDispatcher;
use App\Core\Format\Application\Service\UserNumberFormatService;
use App\Core\Instance\Application\Service\{InstanceContextManagerInterface, RemoteInstanceEngineGateway};
use App\Core\ModuleBuilder\Presentation\Web\BuildersHubWebController;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Translation\Presentation\Api\LanguageTranslationsApiController;
use App\Modules\Workspace\Desk\Calendar\Application\Listener\CalendarInvitationRecordListener;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarIcsGenerator;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarInvitationService;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarInvitationServiceInterface;
use App\Modules\Workspace\Desk\Calendar\Application\Service\CalendarRsvpTokenService;
use App\Modules\Workspace\Desk\Calendar\Application\Service\InboundCalendarReplyProcessor;
use App\Modules\Workspace\Desk\Calendar\Presentation\Web\CalendarRsvpWebController;
use App\Modules\Workspace\Desk\Dav\Application\Listener\DavSyncRecordListener;
use App\Modules\Workspace\Desk\Dav\Application\Service\DavQueueDispatcher;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapGeocodingService;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfilePermissionRepositoryInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Cache\CacheInterface;
use Yiisoft\Di\ServiceProviderInterface;
use App\Modules\Panel\Automation\Workflows\Application\Listener\WorkflowRecordLifecycleListener;
use App\Modules\Panel\Automation\Integrations\Application\Service\EntityRegistryLookupService;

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
                    $c->has(WorkflowRecordLifecycleListener::class)
                        ? $c->get(WorkflowRecordLifecycleListener::class)
                        : null,
                    $calendarListener,
                    $c->has(\App\Core\Sync\Application\Listener\SyncRecordLifecycleListener::class)
                        ? $c->get(\App\Core\Sync\Application\Listener\SyncRecordLifecycleListener::class)
                        : null,
                ],
                $pdo !== null
                    ? new \App\Modules\Workspace\Start\Users\Infrastructure\Listener\UserSessionRevocationListener(
                        new \App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserSessionRepository($pdo)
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
            UiTypeRegistry::class => static fn(ContainerInterface $c): UiTypeRegistry =>
                UiTypeRegistryFactory::fromContainer($c),
            UiTypeValidator::class => static fn(ContainerInterface $c): UiTypeValidator => new UiTypeValidator(
                null,
                $c->has(PermissionGuard::class) ? $c->get(PermissionGuard::class) : null,
                $c->get(UiTypeRegistry::class)
            ),
            UiTypeImportValidator::class => static fn(ContainerInterface $c): UiTypeImportValidator =>
                new UiTypeImportValidator(null, $c->get(UiTypeRegistry::class)),
            UiTypeTransformerPipeline::class => static fn(ContainerInterface $c): UiTypeTransformerPipeline =>
                self::buildTransformerPipeline($c),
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
            PermissionGuard::class => static fn(ContainerInterface $c): PermissionGuard => new PermissionGuard(
                accessRepo: $c->has(AccessRepositoryInterface::class)
                    ? $c->get(AccessRepositoryInterface::class) : null,
                profileRepo: $c->has(ProfilePermissionRepositoryInterface::class)
                    ? $c->get(ProfilePermissionRepositoryInterface::class) : null,
                sharingPolicyService: $c->has(PDO::class)
                    ? \App\Core\Sharing\Application\Service\SharingFieldPolicyService::fromPdo($c->get(PDO::class))
                    : null,
            ),
            UniversalValidationEngine::class => static fn(
                PDO $pdo,
                ?UiTypeValidator $uiTypeValidator = null,
                ?PermissionGuard $guard = null,
            ): UniversalValidationEngine => new UniversalValidationEngine(
                $pdo, null, null, $uiTypeValidator, null, $guard
            ),
            UniversalCrudService::class => static fn(ContainerInterface $c): UniversalCrudService =>
                self::buildUniversalCrudService($c),
        ];
    }

    /** @return array<string, mixed> */
    private function getControllerAndServiceDefinitions(): array
    {
        return [
            CentralEngineApiController::class => static fn(ContainerInterface $c): CentralEngineApiController =>
                new CentralEngineApiController(
                    crudService: $c->get(UniversalCrudService::class),
                    psr17: $c->get(Psr17Factory::class),
                    instanceContextManager: $c->has(InstanceContextManagerInterface::class)
                        ? $c->get(InstanceContextManagerInterface::class) : null,
                    remoteGateway: $c->has(RemoteInstanceEngineGateway::class)
                        ? $c->get(RemoteInstanceEngineGateway::class) : null,
                    hierarchyService: $c->get(HierarchyService::class),
                    pdo: $c->get(PDO::class),
                    relationMmManager: $c->get(RelationMmManager::class),
                    favoriteService: $c->get(RecordFavoriteService::class),
                    pinService: $c->get(RecordPinService::class),
                    extendedActionGateway: $c->get(HtmxEngineExtendedActionGateway::class),
                ),
            PicklistValuesApiController::class => static fn(
                PDO $pdo, Psr17Factory $psr17, ?PermissionGuard $guard = null, ?AuditRepositoryInterface $audit = null
            ): PicklistValuesApiController => new PicklistValuesApiController(
                repoOrPdo: $pdo, psr17: $psr17, permissionGuard: $guard, auditRepo: $audit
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
            RelationMmManager::class => static fn(
                MetadataRepositoryInterface $meta,
                PDO $pdo,
                ?PermissionGuard $guard = null,
                ?RelationMmLinkHookRegistry $mmLinkHooks = null,
            ): RelationMmManager => new RelationMmManager(
                $meta, $pdo, null, $guard !== null ? new RelationMmQueryResolver($guard, null, $pdo) : null,
                $guard, $mmLinkHooks
            ),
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
                $c->get(EntityRegistryLookupService::class),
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

    private static function buildUniversalCrudService(ContainerInterface $c): UniversalCrudService
    {
        $lifecycleHooks = $c->get(RecordLifecycleHookRegistry::class);
        $dispatcher = $c->get(EventDispatcherInterface::class);
        $meta = $c->get(MetadataRepositoryInterface::class);
        $guard = $c->get(PermissionGuard::class);
        $pm = $c->get(UniversalPersistenceManager::class);
        $tx = $c->get(UiTypeTransformerPipeline::class);
        $collaborators = (new UniversalCrudCollaborators(
            $dispatcher, $c->get(RecordNavigationService::class), $c->get(AuditRepositoryInterface::class),
            $c->get(DynamicDataProviderRegistry::class), $c->get(PrefixGeneratorService::class), $lifecycleHooks
        ))->withLifecycleHookRegistry($lifecycleHooks);
        if ($c->has(MapGeocodingService::class)) {
            $collaborators = $collaborators->withGeocodingService($c->get(MapGeocodingService::class));
        }
        if ($c->has(ProfilePermissionRepositoryInterface::class)) {
            $collaborators = $collaborators->withProfileRepo($c->get(ProfilePermissionRepositoryInterface::class));
        }
        $postPersist = new CrudPostPersistHookDispatcher(
            $pm->getPdo(), $dispatcher, null, $lifecycleHooks, $c->get(PostPersistActionRegistry::class)
        );
        $components = UniversalCrudSubcomponents::createDefault(
            $meta, $guard, $pm, $tx, $dispatcher, $collaborators, ['postPersistDispatcher' => $postPersist]
        );

        return new UniversalCrudService(
            $meta, $guard, $c->get(UniversalQueryBuilder::class), $pm, $tx,
            $c->get(UniversalValidationEngine::class), $collaborators->withComponents($components)
        );
    }

    private static function buildTransformerPipeline(ContainerInterface $c): UiTypeTransformerPipeline
    {
        $formatService = $c->has(UserNumberFormatService::class)
            ? $c->get(UserNumberFormatService::class) : null;
        $extra = $c->has('engine.custom_uitype_transformers')
            ? $c->get('engine.custom_uitype_transformers') : [];
        $regTransformers = $c->has(UiTypeRegistry::class)
            ? $c->get(UiTypeRegistry::class)->transformers() : [];
        $extraList = is_iterable($extra) ? [...$extra] : [];

        return DefaultTransformersFactory::createPipeline(
            $formatService,
            [...$regTransformers, ...$extraList]
        );
    }
}
