<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Navigation\RecordNavigationService;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Registry\UiTypeRegistry;
use App\Core\Engine\Application\Registry\UiTypeRegistryFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\HierarchyService;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Application\Service\RecordFavoriteService;
use App\Core\Engine\Application\Service\RecordPinService;
use App\Core\Engine\Application\Service\RelationMmManager;
use App\Core\Engine\Application\Service\UniversalCrudCollaborators;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Application\Transformer\DefaultTransformersFactory;
use App\Core\Engine\Application\Validator\UiTypeValidator;
use App\Core\Engine\Application\Validator\UniversalValidationEngine;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlFilterUserColumnsRepository;
use App\Core\Engine\Infrastructure\Repository\SqlPrefixRepository;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Api\FilterColumnsApiController;
use App\Core\Engine\Presentation\Api\GridWidgetApiController;
use App\Core\Engine\Presentation\Api\GridWidgetManagementApiController;
use App\Core\Engine\Presentation\Api\KanbanApiController;
use App\Core\Engine\Presentation\Api\MediaUploadApiController;
use App\Core\Engine\Presentation\Api\ModuleFieldsApiController;
use App\Core\Engine\Presentation\Api\ModuleRelationsApiController;
use App\Core\Engine\Presentation\Api\PicklistValuesApiController;
use App\Core\Engine\Presentation\Api\RelationMmApiController;
use App\Core\Engine\Presentation\Web\CentralEngineWebController;
use App\Core\Translation\Presentation\Api\LanguageTranslationsApiController;
use App\Modules\Panel\Server\About\Presentation\Web\AboutRequirementsWebController;
use App\Modules\Panel\Identity\SystemApi\Application\Hook\SystemApiCrudLifecycleHook;
use App\Modules\Panel\Identity\SystemApi\Infrastructure\Repository\SqlApiAccountAdminRepository;
use App\Modules\Panel\Identity\SystemApi\Infrastructure\Repository\SqlSecurityConfigVersionRepository;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowDagEngine;
use App\Modules\Panel\Automation\Workflows\Presentation\Api\WorkflowApiController;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentMentionsQueryService;
use App\Modules\Workspace\Start\Comments\Application\Service\CommentService;
use App\Modules\Workspace\Start\Comments\Presentation\Api\CommentsApiController;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\CommentsHtmxController;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\MentionsHtmxController;
use App\Modules\Workspace\Start\Comments\Presentation\Web\CommentAttachmentDownloadWebController;
use App\Modules\Workspace\Start\Comments\Presentation\Web\MentionsWebController;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentFolderService;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentUploadService;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentVersioningService;
use App\Modules\Workspace\Desk\Documents\Infrastructure\Repository\SqlDocumentFolderRepository;
use App\Modules\Workspace\Desk\Documents\Presentation\Api\DocumentApiController;
use App\Modules\Workspace\Desk\Documents\Presentation\Api\DocumentFolderApiController;
use App\Modules\Workspace\Desk\Documents\Presentation\Web\DocumentDownloadWebController;
use App\Modules\Workspace\Projects\Projects\Application\Service\ProjectGanttDataTransformer;
use App\Modules\Workspace\Projects\Projects\Application\Service\ProjectTaskKanbanRollupService;
use App\Modules\Workspace\Projects\Projects\Infrastructure\Repository\SqlProjectGanttRepository;
use App\Modules\Workspace\Projects\Projects\Presentation\Api\ProjectGanttApiController;
use App\Modules\Panel\Automation\Workflows\Application\Hook\WorkflowCrudLifecycleHook;

/** Configures and instantiates the Central Engine core services, transformer pipeline, and controllers. */
final readonly class BootstrapEngineFactory
{
    public UniversalCrudService $universalCrudService;
    public PermissionGuard $permissionGuard;
    public UiTypeRegistry $uiTypeRegistry;
    public CentralEngineApiController $centralEngineApiController;
    public PicklistValuesApiController $picklistValuesApiController;
    public LanguageTranslationsApiController $languageTranslationsApiController;
    public ModuleFieldsApiController $moduleFieldsApiController;
    public ModuleRelationsApiController $moduleRelationsApiController;
    public RelationMmManager $relationMmManager;
    public RelationMmApiController $relationMmApiController;
    public GridWidgetApiController $gridWidgetApiController;
    public GridWidgetManagementApiController $gridWidgetManagementApiController;
    public CentralEngineWebController $centralEngineWebController;
    public AboutRequirementsWebController $aboutRequirementsWebController;
    public WorkflowApiController $workflowApiController;
    public WorkflowDagEngine $workflowEngine;
    public MediaUploadApiController $mediaUploadApiController;
    public ProjectGanttApiController $projectGanttApiController;
    public KanbanApiController $kanbanApiController;
    public DocumentApiController $documentApiController;
    public DocumentDownloadWebController $documentDownloadWebController;
    public CommentService $commentService;
    public CommentsApiController $commentsApiController;
    public CommentsHtmxController $commentsHtmxController;
    public CommentAttachmentDownloadWebController $commentAttachmentDownloadWebController;
    public CommentMentionsQueryService $commentMentionsQueryService;
    public MentionsWebController $mentionsWebController;
    public MentionsHtmxController $mentionsHtmxController;
    public MetadataRepositoryInterface $metadataRepo;
    public FilterColumnsApiController $filterColumnsApiController;
    private \App\Core\Engine\Application\Service\Relation\RelationMmLinkHookRegistry $mmLinkHooks;
    /** @var array<string, mixed> */
    private array $extendedActionFactories;

    public function __construct(BootstrapEngineContext $context)
    {
        $this->metadataRepo = $context->metadataRepo;
        [
            $this->workflowEngine, $this->workflowApiController, $this->universalCrudService,
            $this->permissionGuard, $this->uiTypeRegistry,
        ] = $this->createCrudAndWorkflow($context);

        [
            $this->picklistValuesApiController, $this->moduleFieldsApiController,
            $this->moduleRelationsApiController, $this->relationMmManager,
            $this->relationMmApiController, $this->centralEngineApiController,
            $this->languageTranslationsApiController, $this->filterColumnsApiController,
        ] = $this->createMetadataAndEngineApis($context);

        [
            $this->gridWidgetApiController, $this->centralEngineWebController,
            $this->mediaUploadApiController, $this->gridWidgetManagementApiController,
            $this->aboutRequirementsWebController,
        ] = (new BootstrapWidgetsFactory())->createWidgetsAndMedia(
            $context, $this->permissionGuard, $this->centralEngineApiController
        );

        [
            $this->projectGanttApiController, $this->kanbanApiController,
            $this->documentApiController, $this->documentDownloadWebController,
        ] = $this->createProjectsAndDocuments($context);

        [
            $this->commentService, $this->commentMentionsQueryService, $this->commentsApiController,
            $this->commentsHtmxController, $this->mentionsWebController,
            $this->mentionsHtmxController, $this->commentAttachmentDownloadWebController,
        ] = (new BootstrapCommentsFactory())->createCommentsSubsystem(
            $context, $this->permissionGuard, $this->universalCrudService
        );
    }

    /**
     * @return array{
     *     0: WorkflowDagEngine, 1: WorkflowApiController, 2: UniversalCrudService,
     *     3: PermissionGuard, 4: UiTypeRegistry
     * }
     */
    private function createCrudAndWorkflow(BootstrapEngineContext $context): array
    {
        $permissionGuard = $context->permissionGuard ?? new PermissionGuard(
            accessRepo: $context->accessRepo,
            profileRepo: $context->profileRepo,
            sharingPolicyService: \App\Core\Sharing\Application\Service\SharingFieldPolicyService::fromPdo(
                $context->pdo
            ),
        );
        $filterBuilder = new \App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder(
            pdo: $context->pdo, guard: $permissionGuard
        );
        $queryBuilder = new UniversalQueryBuilder($context->pdo, new RelationResolver($context->pdo), $filterBuilder);
        $persistenceManager = new UniversalPersistenceManager($context->pdo, $context->userPdo, $context->prefix);
        $uiTypeRegistry = $context->uiTypeRegistry ?? UiTypeRegistryFactory::fromBasePath(
            $context->basePath, $context->appProfile, $context->formatService, $permissionGuard
        );
        $uiTypeVal = new UiTypeValidator(null, $permissionGuard, $uiTypeRegistry);
        $validationEngine = new UniversalValidationEngine(
            $context->pdo, uiTypeValidator: $uiTypeVal, guard: $permissionGuard
        );
        $transformerPipeline = DefaultTransformersFactory::createPipeline(
            $context->formatService, $uiTypeRegistry->transformers()
        );

        $prefixRepo = new SqlPrefixRepository($context->pdo, $context->prefix);
        $prefixGenerator = new PrefixGeneratorService($prefixRepo);

        $navigationService = new RecordNavigationService(
            $context->metadataRepo,
            $permissionGuard,
            $queryBuilder,
            $context->cache
        );

        $workflowFactory = new BootstrapWorkflowFactory();
        $crudRef = (object) ['service' => null];
        $crudResolver = static fn(): ?UniversalCrudServiceInterface => $crudRef->service;
        [$workflowRepo, $workflowEngine] = $workflowFactory->createEngine($context, $crudResolver);
        $tierCompiler = new \App\Core\Api\Application\Compiler\TierApiCompilerService($context->pdo);
        $actorCompiler = new \App\Core\Api\Application\Compiler\ActorApiCompilerService(
            $tierCompiler,
            $permissionGuard
        );
        $basePath = $context->basePath ?? dirname(__DIR__, 4);
        $hookDeps = [
            \PDO::class => $context->pdo,
            MetadataRepositoryInterface::class => $context->metadataRepo,
            PermissionGuard::class => $permissionGuard,
            \Psr\EventDispatcher\EventDispatcherInterface::class => $context->eventDispatcher,
        ];
        $diLifecycleHooks = ModuleDiKeyAggregator::resolveListFromBasePath(
            $basePath, $context->appProfile, ModuleDiKeyAggregator::RECORD_LIFECYCLE_HOOKS_KEY, $hookDeps
        );
        $lifecycleHooks = new \App\Core\Engine\Application\Service\RecordLifecycleHookRegistry(
            new \App\Core\Api\Application\Security\BusinessRecordStateLockGuard($context->pdo, $context->prefix),
            new \App\Core\Api\Application\Compiler\ApiManifestInvalidationService($tierCompiler, $actorCompiler),
            $context->metadataRepo,
            $workflowEngine,
            $permissionGuard,
            $diLifecycleHooks
        );
        $lifecycleHooks->register(new SystemApiCrudLifecycleHook(
            new SqlApiAccountAdminRepository($context->pdo),
            new SqlSecurityConfigVersionRepository($context->pdo),
            $permissionGuard
        ));
        $lifecycleHooks->register(new \App\Core\Settings\Application\Hook\SettingsParametersCrudLifecycleHook());
        $lifecycleHooks->register(new \App\Core\Content\Pages\Application\Hook\CmsContentVersionLifecycleHook(
            $context->pdo
        ));
        $lifecycleHooks->register(new WorkflowCrudLifecycleHook(
            $context->pdo,
            $permissionGuard,
            $workflowRepo
        ));
        $lifecycleHooks->register(new \App\Core\Engine\Application\Hook\MetadataCatalogCacheInvalidationHook());
        $this->mmLinkHooks = new \App\Core\Engine\Application\Service\Relation\RelationMmLinkHookRegistry(
            ModuleDiKeyAggregator::resolveListFromBasePath(
                $basePath, $context->appProfile, ModuleDiKeyAggregator::RELATION_MM_HOOKS_KEY, $hookDeps
            )
        );
        $this->extendedActionFactories = ModuleDiKeyAggregator::resolveMapFromBasePath(
            $basePath, $context->appProfile, ModuleDiKeyAggregator::EXTENDED_ACTION_FACTORIES_KEY, $hookDeps
        );
        $postPersistActions = new \App\Core\Engine\Application\Service\PostPersistActionRegistry(
            ModuleDiKeyAggregator::resolveMapFromBasePath(
                $basePath, $context->appProfile, ModuleDiKeyAggregator::POST_PERSIST_ACTIONS_KEY, $hookDeps
            )
        );
        foreach (
            \App\Core\Installer\Service\WorkspaceExtensionBridge::getRecordLifecycleHooks(
                $context->pdo,
                $context->prefix
            ) as $extensionHook
        ) {
            $lifecycleHooks->register($extensionHook);
        }

        $collaborators = (new UniversalCrudCollaborators(
            $context->eventDispatcher, $navigationService, $context->auditRepo,
            $context->dataProviderRegistry, $prefixGenerator, $lifecycleHooks
        ))->withLifecycleHookRegistry($lifecycleHooks);
        if ($context->profileRepo !== null) {
            $collaborators = $collaborators->withProfileRepo($context->profileRepo);
        }
        $postPersist = new \App\Core\Engine\Application\Service\CrudPostPersistHookDispatcher(
            $context->pdo, $context->eventDispatcher, null, $lifecycleHooks, $postPersistActions
        );
        $components = \App\Core\Engine\Application\Service\UniversalCrudSubcomponents::createDefault(
            $context->metadataRepo, $permissionGuard, $persistenceManager,
            $transformerPipeline, $context->eventDispatcher, $collaborators,
            ['postPersistDispatcher' => $postPersist]
        );

        $universalCrudService = new UniversalCrudService(
            $context->metadataRepo, $permissionGuard, $queryBuilder,
            $persistenceManager, $transformerPipeline, $validationEngine,
            $collaborators->withComponents($components)
        );
        $crudRef->service = $universalCrudService;
        $workflowApiController = $workflowFactory->createApiController(
            $context, $workflowRepo, $workflowEngine, $permissionGuard, $universalCrudService
        );

        return [$workflowEngine, $workflowApiController, $universalCrudService, $permissionGuard, $uiTypeRegistry];
    }

    /**
     * @return array{
     *     0: PicklistValuesApiController, 1: ModuleFieldsApiController,
     *     2: ModuleRelationsApiController, 3: RelationMmManager,
     *     4: RelationMmApiController, 5: CentralEngineApiController,
     *     6: LanguageTranslationsApiController, 7: FilterColumnsApiController
     * }
     */
    private function createMetadataAndEngineApis(BootstrapEngineContext $context): array
    {
        $picklistValuesApiController = new PicklistValuesApiController(
            repoOrPdo: $context->pdo, psr17: $context->psr17Factory,
            permissionGuard: $this->permissionGuard, contextFactory: $context->contextFactory,
            auditRepo: $context->auditRepo
        );
        $moduleFieldsApiController = new ModuleFieldsApiController(
            repoOrPdo: $context->pdo, psr17: $context->psr17Factory,
            metadataRepo: $context->metadataRepo, permissionGuard: $this->permissionGuard
        );
        $moduleRelationsApiController = new ModuleRelationsApiController(
            repoOrPdo: $context->pdo, psr17: $context->psr17Factory,
            metadataRepo: $context->metadataRepo, permissionGuard: $this->permissionGuard
        );
        $relationMmManager = new RelationMmManager(
            $context->metadataRepo, $context->pdo, null,
            new \App\Core\Engine\Application\Service\Relation\RelationMmQueryResolver(
                $this->permissionGuard, null, $context->pdo
            ),
            $this->permissionGuard, $this->mmLinkHooks
        );
        $relationMmApiController = new RelationMmApiController(
            $relationMmManager, $context->twig, $context->psr17Factory, $this->permissionGuard
        );
        $centralEngineApiController = new CentralEngineApiController(
            crudService: $this->universalCrudService, psr17: $context->psr17Factory,
            instanceContextManager: $context->instanceContextManager, remoteGateway: $context->remoteGateway,
            hierarchyService: new HierarchyService($context->pdo, null, $this->permissionGuard),
            pdo: $context->pdo, tablePrefix: $context->prefix, relationMmManager: $relationMmManager,
            favoriteService: new RecordFavoriteService($context->pdo),
            pinService: new RecordPinService($context->pdo),
            extendedActionGateway: new \App\Core\Engine\Application\Service\HtmxEngineExtendedActionGateway(
                $context->pdo, $this->permissionGuard, $this->extendedActionFactories
            ),
        );
        $languageTranslationsApiController = new LanguageTranslationsApiController(
            responseFactory: $context->psr17Factory, queryServiceOrPdo: $context->pdo,
            cacheDir: (new \App\Core\Tier\Application\Service\TierStoragePathResolver())
                ->getTranslationsCachePath(dirname(__DIR__, 4)),
            tablePrefix: $context->prefix, permissionGuard: $this->permissionGuard,
            contextFactory: $context->contextFactory
        );
        $filterColumnsApiController = new FilterColumnsApiController(
            $context->metadataRepo, new SqlFilterUserColumnsRepository($context->pdo, $context->prefix),
            $context->psr17Factory, $context->twig, $this->permissionGuard,
            new \App\Core\Engine\Application\Service\UniversalRecordSecurityPolicy($this->permissionGuard)
        );

        return [
            $picklistValuesApiController, $moduleFieldsApiController, $moduleRelationsApiController,
            $relationMmManager, $relationMmApiController, $centralEngineApiController,
            $languageTranslationsApiController, $filterColumnsApiController,
        ];
    }

    /**
     * @return array{0: ProjectGanttApiController, 1: KanbanApiController,
     *     2: DocumentApiController, 3: DocumentDownloadWebController}
     */
    private function createProjectsAndDocuments(BootstrapEngineContext $context): array
    {
        $projectGanttApiController = new ProjectGanttApiController(
            transformer: new ProjectGanttDataTransformer(), psr17: $context->psr17Factory,
            repository: new SqlProjectGanttRepository($context->pdo, $this->permissionGuard),
            guard: $this->permissionGuard, contextFactory: $context->contextFactory
        );
        $kanbanApiController = new KanbanApiController(
            pdo: $context->pdo, calculatorOrRollup: new ProjectTaskKanbanRollupService($context->pdo),
            psr17: $context->psr17Factory, guard: $this->permissionGuard, contextFactory: $context->contextFactory
        );
        $docVersioningService = new DocumentVersioningService($context->pdo, $context->prefix);
        $docUploadService = new DocumentUploadService(
            $context->pdo, $docVersioningService, documentsPrefix: $context->prefix
        );
        $docFolderService = new DocumentFolderService(
            new SqlDocumentFolderRepository($context->pdo, $context->prefix),
            $this->permissionGuard,
            $this->universalCrudService
        );
        $docFolderController = new DocumentFolderApiController($docFolderService, $context->psr17Factory);
        $documentApiController = new DocumentApiController(
            uploadService: $docUploadService, versioningService: $docVersioningService,
            factory: $context->psr17Factory, permissionGuard: $this->permissionGuard,
            crudService: $this->universalCrudService, folderController: $docFolderController
        );
        $documentDownloadWebController = new DocumentDownloadWebController(
            $docUploadService, $this->universalCrudService, $this->permissionGuard, $context->pdo
        );

        return [
            $projectGanttApiController, $kanbanApiController,
            $documentApiController, $documentDownloadWebController,
        ];
    }

}

