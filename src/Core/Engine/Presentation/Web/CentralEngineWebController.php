<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use App\Core\Engine\Application\RecordTab\{RecordTabBadgeCounterService, RecordTabRegistry};
use App\Core\Engine\Domain\Exception\{ModuleNotFoundException, PermissionDeniedException, RecordNotFoundException};
use App\Core\Engine\Domain\Model\{ModuleMetadata, PermissionContext, RecordTabDescriptor};
use App\Core\Engine\Presentation\Web\Support\{
    CentralModuleWorkspaceRenderer, CrossTierBoardRedirectResolver, EngineWebResponseOrchestrator,
    RecordCreationPrefillResolver, RecordEditPermissionGuard, RecordTitleResolver
};
use App\Core\Tier\Application\Service\{AdminTierContextService, EffectiveModuleTierResolver, TierPrefixResolver};
use App\Core\Cron\Application\Service\CronActivityQueryService;
use App\Core\Engine\Application\Workspace\ModuleWorkspaceRegistry;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Service\RecordQuickTransitionContextBuilder;
use App\Core\Grid\GridRequest;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\RecordView\Application\DTO\RecordViewResolveQuery;
use App\Core\RecordWidget\Application\Service\RecordWidgetModuleConfigService;
use App\Core\Security\Http\SafeReturnUrlResolver;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Yiisoft\Session\SessionInterface;

/** Full-page & surface HTML controller serving module workspace, list, detail, create, and edit views. */
final readonly class CentralEngineWebController
{
    private RecordCreationPrefillResolver $prefillResolver;
    private RecordTitleResolver $titleResolver;
    private RecordEditPermissionGuard $editGuard;
    private RecordWidgetModuleConfigService $widgetsConfigService;
    private CronActivityQueryService $cronActivityService;
    private RecordQuickTransitionContextBuilder $quickTransitionBuilder;
    private CrossTierBoardRedirectResolver $boardRedirect;
    private EngineWebResponseOrchestrator $orchestrator;
    private CentralModuleWorkspaceRenderer $workspaceRenderer;

    public function __construct(
        private TwigEnvironment $twig, Psr17Factory $psr17,
        private CentralEngineApiController $engineApi, private ?SessionInterface $session = null,
        ?RecordWidgetModuleConfigService $widgetsConfigService = null,
        ?CronActivityQueryService $cronActivityService = null,
        ?RecordQuickTransitionContextBuilder $quickTransitionBuilder = null,
        ?ModuleWorkspaceRegistry $workspaceRegistry = null, ?ViewTemplateResolverService $viewTemplateResolver = null,
    ) {
        $this->prefillResolver = new RecordCreationPrefillResolver($engineApi);
        $this->titleResolver = new RecordTitleResolver();
        $crud = $engineApi->getCrudService();
        $this->boardRedirect = new CrossTierBoardRedirectResolver($crud, $psr17);
        $conn = $engineApi->getPdo();
        $prefix = (new TierPrefixResolver(pdo: $conn))->resolvePrefix();
        $this->editGuard = new RecordEditPermissionGuard($crud->getPermissionGuard(), $conn, $prefix);
        $this->widgetsConfigService = $widgetsConfigService ?? new RecordWidgetModuleConfigService();
        $this->cronActivityService = $cronActivityService ?? new CronActivityQueryService();
        $this->quickTransitionBuilder = $quickTransitionBuilder ?? new RecordQuickTransitionContextBuilder($crud);
        $tplResolver = $viewTemplateResolver ?? ($conn !== null ? new ViewTemplateResolverService($conn) : null);
        $this->orchestrator = new EngineWebResponseOrchestrator($twig, $psr17, $tplResolver);
        $this->workspaceRenderer = new CentralModuleWorkspaceRenderer(
            $twig, $psr17, $this->orchestrator, $workspaceRegistry
        );
    }

    public function actionIndex(
        ServerRequestInterface $request, string $moduleName, PermissionContext $context
    ): ResponseInterface {
        try {
            $queryParams = $request->getQueryParams();
            $filterId = isset($queryParams['filter']) ? (int) $queryParams['filter'] : null;
            $level = $this->resolveEffectiveWebLevel($request, $moduleName, $context);
            $gridContext = $this->engineApi->fetchGridContext($moduleName, $filterId, $context, $level);
            $basePath = $this->resolveBasePath($request);
            $moduleObj = $this->applyMenuInitialViewOverride($request, $gridContext['module'] ?? null);
            if ($moduleObj instanceof ModuleMetadata) {
                $gridContext['module'] = $moduleObj;
                $wsRes = $this->workspaceRenderer->tryRenderModuleWorkspace(
                    $request, $moduleObj, $context, array_merge($gridContext, ['base_path' => $basePath])
                );
                if ($wsRes !== null) {
                    return $wsRes;
                }
            }
            $viewData = array_merge($gridContext, [
                'request' => $request, 'base_path' => $basePath,
                'current_user_id' => $context->actorUserId, 'current_module' => $moduleName, 'view_type' => 'list',
            ]);

            return $this->orchestrator->renderSurface($request, 'engine/grid.twig', $viewData, 'list', $context);
        } catch (
            ModuleNotFoundException | RecordNotFoundException
            | PermissionDeniedException | RemoteInstanceApiException $e
        ) {
            return $this->orchestrator->renderExceptionResponse(
                $e, $request, $context, $this->resolveBasePath($request)
            );
        }
    }

    public function actionCreate(
        ServerRequestInterface $request, string $moduleName, PermissionContext $context
    ): ResponseInterface {
        try {
            $queryParams = $request->getQueryParams();
            $level = $this->resolveEffectiveWebLevel($request, $moduleName, $context);
            $moduleContext = $this->engineApi->fetchModuleContext($moduleName, $context, true, $level);
            if (empty($moduleContext['can_create'])) {
                throw PermissionDeniedException::superuserRequired($moduleName);
            }
            $duplicateFromId = isset($queryParams['duplicate_from']) ? (int) $queryParams['duplicate_from'] : null;
            $returnUrl = SafeReturnUrlResolver::resolveFromRequest($request);
            $initialRecord = $this->prefillResolver
                ->resolveDuplicateInitialRecord($moduleName, $duplicateFromId, $context);
            if (isset($queryParams['module_id']) && !isset($initialRecord['module_id'])) {
                $initialRecord['module_id'] = (int) $queryParams['module_id'];
            }
            $sourceModule = isset($queryParams['source_module']) ? (string) $queryParams['source_module'] : null;
            $sourceId = isset($queryParams['source_id']) ? (int) $queryParams['source_id'] : null;
            $fieldsList = $moduleContext['fields'] ?? [];
            $this->prefillResolver->resolveSourceRelationKey($sourceModule, $sourceId, $fieldsList, $initialRecord);
            $this->prefillResolver->populateQueryParamsIntoInitialRecord($fieldsList, $queryParams, $initialRecord);
            $this->prefillResolver->resolvePolymorphicPrefills(
                $moduleName, $sourceModule, $sourceId, $initialRecord, $queryParams, $context
            );
            $moduleObj = $moduleContext['module'] ?? null;
            if ($moduleObj instanceof ModuleMetadata && $moduleObj->isCalendarModule()) {
                $this->prefillResolver->resolveInitialCalendarDates($initialRecord);
            }
            $template = match (true) {
                isset($queryParams['modal']) && (string) $queryParams['modal'] === '1' => 'engine/modal_create.twig',
                isset($queryParams['popup']) && (string) $queryParams['popup'] === '1' => 'engine/popup_create.twig',
                default => 'engine/create.twig',
            };
            $defaultMode = ($moduleObj instanceof ModuleMetadata) ? $moduleObj->defaultCreateMode : 'standard';
            $createMode = isset($queryParams['create_mode']) ? (string) $queryParams['create_mode'] : $defaultMode;
            $presentationMode = $this->resolvePresentationMode($moduleObj, $queryParams);
            $extras = $this->engineApi->fetchTemplateExtras($moduleObj, $moduleName, $context, $level);
            $viewData = array_merge($moduleContext, $extras, [
                'request' => $request, 'record' => $initialRecord, 'duplicate_from' => $duplicateFromId,
                'current_user_id' => $context->actorUserId, 'current_module' => $moduleName, 'view_type' => 'create',
                'current_level' => $level ?? ($moduleContext['current_level'] ?? null), 'return_url' => $returnUrl,
                'source_module' => $sourceModule, 'source_id' => $sourceId, 'create_mode' => $createMode,
                'presentation_mode' => $presentationMode, 'base_path' => $this->resolveBasePath($request),
            ]);

            return $this->orchestrator->renderSurface($request, $template, $viewData, 'create', $context);
        } catch (
            ModuleNotFoundException | RecordNotFoundException
            | PermissionDeniedException | RemoteInstanceApiException $e
        ) {
            return $this->orchestrator->renderExceptionResponse(
                $e, $request, $context, $this->resolveBasePath($request)
            );
        }
    }

    public function actionDetail(
        ServerRequestInterface $request, string $moduleName, int $id, PermissionContext $context
    ): ResponseInterface {
        return $this->boardRedirect->redirectFor($request, $moduleName, $context, $this->resolveBasePath($request))
            ?? $this->renderDetailPage($request, $moduleName, $id, $context);
    }

    private function renderDetailPage(
        ServerRequestInterface $request, string $moduleName, int $id, PermissionContext $context
    ): ResponseInterface {
        try {
            $queryParams = $request->getQueryParams();
            $returnUrl = SafeReturnUrlResolver::resolveFromRequest($request);
            $level = $this->resolveEffectiveWebLevel($request, $moduleName, $context);
            $moduleContext = $this->engineApi->fetchModuleContext($moduleName, $context, false, $level);
            $record = $this->engineApi->fetchRecord($moduleName, $id, $context, $level);
            $title = $this->titleResolver->resolveTitle($moduleContext['fields'], $record, $id);
            $rawFilter = $queryParams['filter'] ?? $queryParams['filter_id'] ?? null;
            $filterId = $rawFilter !== null ? (int) $rawFilter : null;
            $navigation = $this->engineApi->fetchNavigation(
                $moduleName, $id, GridRequest::fromRequest($request), $context, $filterId
            );
            $hierarchy = $this->engineApi->fetchHierarchy($moduleName, $id, $context, $level);
            /** @var ModuleMetadata $module */
            $module = $moduleContext['module'];
            $widgetsConfig = $this->widgetsConfigService->resolveModuleConfig(
                $moduleName, $module->id, $context->actorUserId
            );
            $requestedView = isset($queryParams['record_view']) && is_string($queryParams['record_view'])
                ? trim($queryParams['record_view']) : null;
            $resolvedView = $this->engineApi->resolveRecordViewState(new RecordViewResolveQuery(
                moduleName: $moduleName, recordId: $id, record: $record,
                sections: is_array($moduleContext['sections'] ?? null) ? $moduleContext['sections'] : [],
                baseWidgetsConfig: $widgetsConfig, context: $context,
                requestedViewSlug: $requestedView, level: $level,
            ), $this->resolveSession($request));
            [$linkedEmails, $ticketContext, $mailboxes, $checklistState] = $this->resolveDetailAuxData(
                $moduleName, $id, $record, $moduleContext, $context, $level, $resolvedView->isCustomWorkspace()
            );
            $quickActions = $this->quickTransitionBuilder->buildContext(
                $module, is_array($moduleContext['fields'] ?? null) ? $moduleContext['fields'] : [], $record, $context
            );
            $rawRequestedTab = isset($queryParams['tab']) && is_string($queryParams['tab'])
                && preg_match('/^[a-zA-Z0-9_-]{1,64}$/', trim($queryParams['tab'])) === 1
                ? trim($queryParams['tab']) : null;
            $resolvedViewVars = $resolvedView->toTwigViewVariables();
            $visRelKeys = is_array($resolvedViewVars['visible_relation_keys'] ?? null)
                ? $resolvedViewVars['visible_relation_keys'] : [];
            $tabBadges = (new RecordTabBadgeCounterService())->buildBadgeCounts(
                $module, $record, $linkedEmails, $hierarchy
            );
            $tabState = (new RecordTabRegistry($this->engineApi->getCrudService()->getPermissionGuard()))
                ->resolveWorkspaceTabs($module, 'detail', $context, $visRelKeys, $rawRequestedTab, $tabBadges);
            $resolvedTabs = array_map(static fn(RecordTabDescriptor $d): array => $d->toArray(), $tabState['tabs']);
            $slug = (string) ($resolvedViewVars['active_record_view_slug'] ?? 'default');
            $extras = $this->engineApi->fetchTemplateExtras($module, $moduleName, $context, $level, $slug, $record);
            $fieldsList = is_array($moduleContext['fields'] ?? null) ? $moduleContext['fields'] : [];
            $isStateLocked = $this->editGuard->isRecordStateLocked($moduleName, $record, $fieldsList, $context);
            $viewData = array_merge($moduleContext, $extras, [
                'request' => $request, 'record' => $record, 'record_id' => $id, 'record_title' => $title,
                'is_record_state_locked' => $isStateLocked,
                'linked_emails' => $linkedEmails, 'linked_email' => $linkedEmails[0] ?? null,
                'ticket_context' => $ticketContext, 'mailboxes' => $mailboxes,
                'navigation' => $navigation, 'hierarchy' => $hierarchy,
                'hierarchy_count' => $hierarchy['related_count'] ?? 0,
                'has_hierarchy' => $hierarchy['has_hierarchy'] ?? false,
                'current_user_id' => $context->actorUserId, 'current_module' => $moduleName, 'view_type' => 'detail',
                'current_level' => $level ?? ($moduleContext['current_level'] ?? null), 'return_url' => $returnUrl,
                'query_params' => $queryParams, 'query_string' => $request->getUri()->getQuery(),
                'cron_activity_data' => $this->resolveCronActivityData($module, $moduleName, $id),
                'checklist_state' => $checklistState,
                'active_record_tab' => $tabState['active_tab_id'] ?? $rawRequestedTab,
                'resolved_extension_tabs' => $resolvedTabs,
                'quick_status_context' => $quickActions['quick_status'],
                'manual_workflows' => $quickActions['manual_workflows'],
                'base_path' => $this->resolveBasePath($request),
            ], $resolvedViewVars);

            return $this->orchestrator->renderSurface($request, 'engine/detail.twig', $viewData, 'detail', $context);
        } catch (
            ModuleNotFoundException | RecordNotFoundException
            | PermissionDeniedException | RemoteInstanceApiException $e
        ) {
            return $this->orchestrator->renderExceptionResponse(
                $e, $request, $context, $this->resolveBasePath($request)
            );
        }
    }

    public function actionEdit(
        ServerRequestInterface $request, string $moduleName, int $id, PermissionContext $context
    ): ResponseInterface {
        return $this->boardRedirect->redirectFor($request, $moduleName, $context, $this->resolveBasePath($request))
            ?? $this->renderEditPage($request, $moduleName, $id, $context);
    }

    private function renderEditPage(
        ServerRequestInterface $request, string $moduleName, int $id, PermissionContext $context
    ): ResponseInterface {
        try {
            $queryParams = $request->getQueryParams();
            $returnUrl = SafeReturnUrlResolver::resolveFromRequest($request);
            $level = $this->resolveEffectiveWebLevel($request, $moduleName, $context);
            $moduleContext = $this->engineApi->fetchModuleContext($moduleName, $context, true, $level);
            /** @var ModuleMetadata $module */
            $module = $moduleContext['module'];
            $record = $this->engineApi->fetchRecord($moduleName, $id, $context, $level);
            $targetField = isset($queryParams['field']) ? trim((string) $queryParams['field']) : '';
            $fieldsList = is_array($moduleContext['fields'] ?? null) ? $moduleContext['fields'] : [];
            $proposed = $targetField !== '' ? [$targetField => $record[$targetField] ?? null] : [];
            $this->editGuard->assertCanEditRecord($moduleName, $record, $context, $module, $proposed, $fieldsList);
            $title = $this->titleResolver->resolveTitle($fieldsList, $record, $id);
            $hierarchy = $this->engineApi->fetchHierarchy($moduleName, $id, $context, $level);
            $widgetsConfig = $this->widgetsConfigService->resolveModuleConfig(
                $moduleName, $module->id, $context->actorUserId
            );
            $isModal = isset($queryParams['modal']) && (string) $queryParams['modal'] === '1';
            $isPopup = isset($queryParams['popup']) && (string) $queryParams['popup'] === '1';
            $template = match (true) {
                $isModal && $targetField !== '' => 'engine/modal_field_quick_edit.twig',
                $isModal => 'engine/modal_create.twig',
                $isPopup => 'engine/popup_create.twig',
                default => 'engine/edit.twig',
            };
            $edt = 'edit_form';
            $extras = $this->engineApi->fetchTemplateExtras($module, $moduleName, $context, $level, $edt, $record);
            $viewData = array_merge($moduleContext, $extras, [
                'request' => $request, 'record' => $record, 'record_id' => $id, 'record_title' => $title,
                'target_field_key' => $targetField, 'hierarchy' => $hierarchy,
                'hierarchy_count' => $hierarchy['related_count'] ?? 0,
                'has_hierarchy' => $hierarchy['has_hierarchy'] ?? false,
                'current_user_id' => $context->actorUserId, 'current_module' => $moduleName, 'view_type' => 'edit',
                'current_level' => $level ?? ($moduleContext['current_level'] ?? null), 'return_url' => $returnUrl,
                'record_widgets_config' => $widgetsConfig,
                'cron_activity_data' => $this->resolveCronActivityData($module, $moduleName, $id),
                'base_path' => $this->resolveBasePath($request),
            ]);

            return $this->orchestrator->renderSurface($request, $template, $viewData, 'edit', $context);
        } catch (
            ModuleNotFoundException | RecordNotFoundException
            | PermissionDeniedException | RemoteInstanceApiException $e
        ) {
            return $this->orchestrator->renderExceptionResponse(
                $e, $request, $context, $this->resolveBasePath($request)
            );
        }
    }

    private function applyMenuInitialViewOverride(ServerRequestInterface $request, mixed $moduleObj): mixed
    {
        if (!$moduleObj instanceof ModuleMetadata) {
            return $moduleObj;
        }
        $params = $this->orchestrator->extractMenuRoute($request)?->routeParams() ?? [];
        $initialView = isset($params['initial_view']) && is_string($params['initial_view'])
            ? strtolower(trim($params['initial_view'])) : '';
        if (in_array($initialView, ['list', 'cards', 'kanban', 'calendar', 'gantt', 'tree'], true)) {
            return $moduleObj->withTreeViewState($moduleObj->hasTree || $initialView === 'tree', $initialView);
        }

        return $moduleObj;
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $candidate = $request->getAttribute('base_path') ?? ($this->twig->getGlobals()['base_path'] ?? '');

        return is_string($candidate) ? $candidate : '';
    }

    private function resolveSession(ServerRequestInterface $req): ?SessionInterface
    {
        $attr = $req->getAttribute('session');
        return $this->session ?? ($attr instanceof SessionInterface ? $attr : null);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $ctxData
     * @return array{0: list<array<string, mixed>>, 1: mixed, 2: array<int, mixed>, 3: mixed}
     */
    private function resolveDetailAuxData(
        string $modName, int $id, array $record,
        array $ctxData, PermissionContext $ctx, ?string $level, bool $skipForCustomWs,
    ): array {
        /** @var ModuleMetadata $m */
        $m = $ctxData['module'];
        $withEmails = !$skipForCustomWs && $m->supportsEmailThread();
        $emails = $withEmails ? $this->engineApi->fetchLinkedEmailsForRecord($modName, $id, $ctx) : [];
        $tkt = $withEmails ? $this->engineApi->fetchTicketEmailContext($modName, $id, $ctx) : null;
        $boxes = $withEmails ? $this->engineApi->fetchActiveMailboxes($ctx) : [];
        $chk = (!$skipForCustomWs && !empty($ctxData['has_checklist']))
            ? $this->engineApi->fetchChecklistDetailState($modName, $id, $record, $ctxData['fields'], $ctx, $level)
            : null;
        return [$emails, $tkt, $boxes, $chk];
    }

    private function resolveCronActivityData(ModuleMetadata $m, string $moduleName, int $id): ?array
    {
        $isCron = $m->supportsCronActivity()
            || ModuleMetadata::matchesBootstrapCapability($moduleName, 'cron_scheduler');
        return (!$isCron || $id <= 0) ? null : $this->cronActivityService->getActivityPayload($id, '24h');
    }

    /** @param array<string, mixed> $queryParams */
    private function resolvePresentationMode(?object $moduleObj, array $queryParams): string
    {
        $default = $moduleObj instanceof ModuleMetadata ? $moduleObj->createPresentationMode : 'drawer';

        return isset($queryParams['presentation']) ? (string) $queryParams['presentation'] : $default;
    }

    private function resolveEffectiveWebLevel(
        ServerRequestInterface $req, string $moduleName, PermissionContext $ctx
    ): ?string {
        $q = $req->getQueryParams();
        $raw = $q['level'] ?? ($q['tier'] ?? null);
        $explicit = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
        $sess = $this->resolveSession($req);
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId);
        if ($actorTier === null || !$actorTier->supportsMultiTierManagement() || $sess === null) {
            return $explicit;
        }
        $resolver = new EffectiveModuleTierResolver(
            new AdminTierContextService($sess),
            $this->engineApi->getCrudService()->getMetadataRepository()
        );
        $enforced = $resolver->enforceForPanelModule($moduleName, $explicit);

        return $explicit !== null || !$enforced->isControlPlane() ? $enforced->value : null;
    }
}
