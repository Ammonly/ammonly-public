<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Application\Service\CronActivityQueryService;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Engine\Presentation\Service\RecordQuickTransitionContextBuilder;
use App\Core\Engine\Presentation\Web\Support\CrossTierBoardRedirectResolver;
use App\Core\Engine\Presentation\Web\Support\RecordCreationPrefillResolver;
use App\Core\Engine\Presentation\Web\Support\RecordEditPermissionGuard;
use App\Core\Engine\Presentation\Web\Support\RecordTitleResolver;
use App\Core\Grid\GridRequest;
use App\Core\RecordView\Application\DTO\RecordViewResolveQuery;
use App\Core\RecordWidget\Application\Service\RecordWidgetModuleConfigService;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Full-page HTML controller serving module list, detail, create, and edit views.
 */
final readonly class CentralEngineWebController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';

    private RecordCreationPrefillResolver $prefillResolver;
    private RecordTitleResolver $titleResolver;
    private RecordEditPermissionGuard $editGuard;
    private RecordWidgetModuleConfigService $widgetsConfigService;
    private CronActivityQueryService $cronActivityService;
    private RecordQuickTransitionContextBuilder $quickTransitionBuilder;
    private CrossTierBoardRedirectResolver $boardRedirect;

    public function __construct(
        private TwigEnvironment                $twig,
        private Psr17Factory                   $psr17,
        private CentralEngineApiController     $engineApi,
        private ?SessionInterface              $session = null,
        ?RecordWidgetModuleConfigService       $widgetsConfigService = null,
        ?CronActivityQueryService              $cronActivityService = null,
        ?RecordQuickTransitionContextBuilder   $quickTransitionBuilder = null,
    ) {
        $this->prefillResolver = new RecordCreationPrefillResolver($engineApi);
        $this->titleResolver   = new RecordTitleResolver();
        $this->boardRedirect   = new CrossTierBoardRedirectResolver($engineApi->getCrudService(), $psr17);
        $conn = $engineApi->getPdo();
        $prefix = (new \App\Core\Tier\Application\Service\TierPrefixResolver(pdo: $conn))->resolvePrefix();
        $this->editGuard = new RecordEditPermissionGuard(
            $engineApi->getCrudService()->getPermissionGuard(), $conn, $prefix
        );
        $this->widgetsConfigService   = $widgetsConfigService ?? new RecordWidgetModuleConfigService();
        $this->cronActivityService    = $cronActivityService ?? new CronActivityQueryService();
        $this->quickTransitionBuilder = $quickTransitionBuilder
            ?? new RecordQuickTransitionContextBuilder($engineApi->getCrudService());
    }

    public function actionIndex(
        ServerRequestInterface $request,
        string                 $moduleName,
        PermissionContext      $context
    ): ResponseInterface {
        try {
            $queryParams  = $request->getQueryParams();
            $filterId     = isset($queryParams['filter']) ? (int) $queryParams['filter'] : null;
            $rawLevel     = $queryParams['level'] ?? ($queryParams['tier'] ?? null);
            $level        = is_string($rawLevel) && trim($rawLevel) !== '' ? trim($rawLevel) : null;

            $gridContext = $this->engineApi->fetchGridContext($moduleName, $filterId, $context, $level);

            $viewData = array_merge($gridContext, [
                'request' => $request, 'base_path' => $this->resolveBasePath($request),
                'current_user_id' => $context->actorUserId, 'current_module' => $moduleName, 'view_type' => 'list',
            ]);

            return $this->htmlResponse($this->twig->render('engine/grid.twig', $viewData));
        } catch (ModuleNotFoundException) {
            return $this->psr17->createResponse(404);
        } catch (PermissionDeniedException) {
            return $this->psr17->createResponse(403);
        }
    }

    /** Renders the universal record creation form page. */
    public function actionCreate(
        ServerRequestInterface $request,
        string                 $moduleName,
        PermissionContext      $context
    ): ResponseInterface {
        try {
            $queryParams     = $request->getQueryParams();
            $rawLevel        = $queryParams['level'] ?? ($queryParams['tier'] ?? null);
            $level           = is_string($rawLevel) && trim($rawLevel) !== '' ? trim($rawLevel) : null;
            $moduleContext   = $this->engineApi->fetchModuleContext($moduleName, $context, true, $level);

            $duplicateFromId = isset($queryParams['duplicate_from']) ? (int) $queryParams['duplicate_from'] : null;
            $returnUrl       = $this->resolveReturnUrl($queryParams);
            $initialRecord   = $this->prefillResolver
                ->resolveDuplicateInitialRecord($moduleName, $duplicateFromId, $context);
            if (isset($queryParams['module_id']) && !isset($initialRecord['module_id'])) {
                $initialRecord['module_id'] = (int) $queryParams['module_id'];
            }
            $sourceModule = isset($queryParams['source_module']) ? (string) $queryParams['source_module'] : null;
            $sourceId     = isset($queryParams['source_id']) ? (int) $queryParams['source_id'] : null;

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

            $isModal  = isset($queryParams['modal']) && (string) $queryParams['modal'] === '1';
            $isPopup  = isset($queryParams['popup']) && (string) $queryParams['popup'] === '1';
            $template = match (true) {
                $isModal => 'engine/modal_create.twig',
                $isPopup => 'engine/popup_create.twig',
                default  => 'engine/create.twig',
            };

            $defaultMode = ($moduleObj instanceof ModuleMetadata) ? $moduleObj->defaultCreateMode : 'standard';
            $createMode = isset($queryParams['create_mode']) ? (string) $queryParams['create_mode'] : $defaultMode;
            $presentationMode = $this->resolvePresentationMode($moduleObj, $queryParams);

            $extras = $this->engineApi->fetchTemplateExtras($moduleObj, $moduleName);
            $viewData = array_merge($moduleContext, $extras, [
                'request' => $request, 'record' => $initialRecord, 'duplicate_from' => $duplicateFromId,
                'current_user_id' => $context->actorUserId, 'current_module' => $moduleName, 'view_type' => 'create',
                'current_level' => $level ?? ($moduleContext['current_level'] ?? null), 'return_url' => $returnUrl,
                'source_module' => $sourceModule, 'source_id' => $sourceId, 'create_mode' => $createMode,
                'presentation_mode' => $presentationMode, 'base_path' => $this->resolveBasePath($request),
            ]);

            return $this->htmlResponse($this->twig->render($template, $viewData));
        } catch (ModuleNotFoundException) {
            return $this->psr17->createResponse(404);
        } catch (PermissionDeniedException) {
            return $this->psr17->createResponse(403);
        }
    }

    /** Renders the universal record detail / preview page. */
    public function actionDetail(
        ServerRequestInterface $request,
        string                 $moduleName,
        int                    $id,
        PermissionContext      $context
    ): ResponseInterface {
        return $this->boardRedirect->redirectFor($request, $moduleName, $context, $this->resolveBasePath($request))
            ?? $this->renderDetailPage($request, $moduleName, $id, $context);
    }

    private function renderDetailPage(
        ServerRequestInterface $request,
        string                 $moduleName,
        int                    $id,
        PermissionContext      $context
    ): ResponseInterface {
        try {
            $queryParams   = $request->getQueryParams();
            $returnUrl     = $this->resolveReturnUrl($queryParams);
            $rawLevel      = $queryParams['level'] ?? ($queryParams['tier'] ?? null);
            $level         = is_string($rawLevel) && trim($rawLevel) !== '' ? trim($rawLevel) : null;
            $moduleContext = $this->engineApi->fetchModuleContext($moduleName, $context, false, $level);
            $record        = $this->engineApi->fetchRecord($moduleName, $id, $context, $level);
            $title         = $this->titleResolver->resolveTitle($moduleContext['fields'], $record, $id);

            $gridRequest   = GridRequest::fromRequest($request);
            $rawFilter     = $queryParams['filter'] ?? $queryParams['filter_id'] ?? null;
            $filterId      = $rawFilter !== null ? (int) $rawFilter : null;
            $navigation     = $this->engineApi->fetchNavigation($moduleName, $id, $gridRequest, $context, $filterId);
            $hierarchy      = $this->engineApi->fetchHierarchy($moduleName, $id, $context, $level);
            /** @var ModuleMetadata $module */
            $module         = $moduleContext['module'];
            $supportsEmails = $module->supportsEmailThread();
            $linkedEmails   = $supportsEmails
                ? $this->engineApi->fetchLinkedEmailsForRecord($moduleName, $id, $context) : [];
            $linkedEmail    = $linkedEmails[0] ?? null;
            $ticketContext  = $supportsEmails
                ? $this->engineApi->fetchTicketEmailContext($moduleName, $id, $context) : null;
            $mailboxes      = $supportsEmails ? $this->engineApi->fetchActiveMailboxes($context) : [];
            $widgetsConfig  = $this->widgetsConfigService->resolveModuleConfig(
                $moduleName, $module->id, $context->actorUserId
            );
            $requestedView  = isset($queryParams['record_view']) && is_string($queryParams['record_view'])
                ? trim($queryParams['record_view'])
                : null;
            $resolvedView   = $this->engineApi->resolveRecordViewState(new RecordViewResolveQuery(
                moduleName: $moduleName, recordId: $id, record: $record,
                sections: is_array($moduleContext['sections'] ?? null) ? $moduleContext['sections'] : [],
                baseWidgetsConfig: $widgetsConfig, context: $context,
                requestedViewSlug: $requestedView, level: $level,
            ), $this->resolveSession($request));
            $cronActivity   = $this->resolveCronActivityData($module, $moduleName, $id);
            $checklistState = !empty($moduleContext['has_checklist'])
                ? $this->engineApi->fetchChecklistDetailState(
                    $moduleName, $id, $record, $moduleContext['fields'], $context, $level
                )
                : null;
            $quickActions = $this->quickTransitionBuilder->buildContext(
                $module, is_array($moduleContext['fields'] ?? null) ? $moduleContext['fields'] : [], $record, $context
            );
            $extras = $this->engineApi->fetchTemplateExtras($module, $moduleName);
            $viewData = array_merge($moduleContext, $extras, [
                'request' => $request, 'record' => $record, 'record_id' => $id, 'record_title' => $title,
                'linked_emails' => $linkedEmails, 'linked_email' => $linkedEmail, 'ticket_context' => $ticketContext,
                'mailboxes' => $mailboxes, 'navigation' => $navigation, 'hierarchy' => $hierarchy,
                'hierarchy_count' => $hierarchy['related_count'] ?? 0,
                'has_hierarchy' => $hierarchy['has_hierarchy'] ?? false,
                'current_user_id' => $context->actorUserId, 'current_module' => $moduleName, 'view_type' => 'detail',
                'current_level' => $level ?? ($moduleContext['current_level'] ?? null), 'return_url' => $returnUrl,
                'query_params' => $queryParams, 'query_string' => $request->getUri()->getQuery(),
                'cron_activity_data' => $cronActivity, 'checklist_state' => $checklistState,
                'quick_status_context' => $quickActions['quick_status'],
                'manual_workflows' => $quickActions['manual_workflows'],
                'base_path' => $this->resolveBasePath($request),
            ], $resolvedView->toTwigViewVariables());

            return $this->renderDetailResponse($request, $viewData);
        } catch (ModuleNotFoundException | RecordNotFoundException) {
            return $this->psr17->createResponse(404);
        } catch (PermissionDeniedException) {
            return $this->psr17->createResponse(403);
        }
    }

    /** Renders the universal record edit form page. */
    public function actionEdit(
        ServerRequestInterface $request,
        string                 $moduleName,
        int                    $id,
        PermissionContext      $context
    ): ResponseInterface {
        return $this->boardRedirect->redirectFor($request, $moduleName, $context, $this->resolveBasePath($request))
            ?? $this->renderEditPage($request, $moduleName, $id, $context);
    }

    private function renderEditPage(
        ServerRequestInterface $request,
        string                 $moduleName,
        int                    $id,
        PermissionContext      $context
    ): ResponseInterface {
        try {
            $queryParams   = $request->getQueryParams();
            $returnUrl     = $this->resolveReturnUrl($queryParams);
            $rawLevel      = $queryParams['level'] ?? ($queryParams['tier'] ?? null);
            $level         = is_string($rawLevel) && trim($rawLevel) !== '' ? trim($rawLevel) : null;
            $moduleContext = $this->engineApi->fetchModuleContext($moduleName, $context, true, $level);
            $record        = $this->engineApi->fetchRecord($moduleName, $id, $context, $level);
            $this->editGuard->assertCanEditRecord($moduleName, $record, $context);
            $title         = $this->titleResolver->resolveTitle($moduleContext['fields'], $record, $id);
            $hierarchy     = $this->engineApi->fetchHierarchy($moduleName, $id, $context, $level);
            /** @var ModuleMetadata $module */
            $module        = $moduleContext['module'];
            $widgetsConfig = $this->widgetsConfigService->resolveModuleConfig(
                $moduleName,
                $module->id,
                $context->actorUserId
            );
            $cronActivity  = $this->resolveCronActivityData($module, $moduleName, $id);

            $targetField = isset($queryParams['field']) ? (string) $queryParams['field'] : '';
            $isModal  = isset($queryParams['modal']) && (string) $queryParams['modal'] === '1';
            $isPopup  = isset($queryParams['popup']) && (string) $queryParams['popup'] === '1';
            $template = match (true) {
                $isModal && $targetField !== '' => 'engine/modal_field_quick_edit.twig',
                $isModal => 'engine/modal_create.twig',
                $isPopup => 'engine/popup_create.twig',
                default  => 'engine/edit.twig',
            };

            $extras = $this->engineApi->fetchTemplateExtras($module, $moduleName);
            $viewData = array_merge($moduleContext, $extras, [
                'request'               => $request,
                'record'                => $record,
                'record_id'             => $id,
                'record_title'          => $title,
                'target_field_key'      => $targetField,
                'hierarchy'             => $hierarchy,
                'hierarchy_count'       => $hierarchy['related_count'] ?? 0,
                'has_hierarchy'         => $hierarchy['has_hierarchy'] ?? false,
                'current_user_id'       => $context->actorUserId,
                'current_module'        => $moduleName,
                'view_type'             => 'edit',
                'current_level'         => $level ?? ($moduleContext['current_level'] ?? null),
                'return_url'            => $returnUrl,
                'record_widgets_config' => $widgetsConfig,
                'cron_activity_data'    => $cronActivity,
                'base_path'             => $this->resolveBasePath($request),
            ]);

            return $this->htmlResponse($this->twig->render($template, $viewData));
        } catch (ModuleNotFoundException | RecordNotFoundException) {
            return $this->psr17->createResponse(404);
        } catch (PermissionDeniedException) {
            return $this->psr17->createResponse(403);
        }
    }

    /** Resolves tier base path from request attribute or Twig globals fallback. */
    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('base_path');
        if (is_string($attr)) {
            return $attr;
        }
        $global = $this->twig->getGlobals()['base_path'] ?? '';

        return is_string($global) ? $global : '';
    }

    /** Builds standard 200 HTML response. */
    private function htmlResponse(string $html): ResponseInterface
    {
        $response = $this->psr17->createResponse(200)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }

    /** @return array<string, mixed>|null */
    private function resolveCronActivityData(
        ModuleMetadata $module,
        string $moduleName,
        int $recordId
    ): ?array {
        $isCron = $module->supportsCronActivity()
            || ModuleMetadata::matchesBootstrapCapability($moduleName, 'cron_scheduler');
        if (!$isCron || $recordId <= 0) {
            return null;
        }

        return $this->cronActivityService->getActivityPayload($recordId, '24h');
    }

    /** @param array<string, mixed> $queryParams */
    private function resolvePresentationMode(?object $moduleObj, array $queryParams): string
    {
        if (isset($queryParams['presentation'])) {
            return (string) $queryParams['presentation'];
        }

        return $moduleObj instanceof ModuleMetadata ? $moduleObj->createPresentationMode : 'drawer';
    }

    /** @param array<string, mixed> $params */
    private function resolveReturnUrl(array $params): ?string
    {
        $raw = isset($params['return_url']) ? (string) $params['return_url'] : '';
        $norm = $raw !== '' ? SafeRedirectPathNormalizer::normalize($raw, '') : '';

        return $norm !== '' ? $norm : null;
    }

    /** @param array<string, mixed> $viewData */
    private function renderDetailResponse(ServerRequestInterface $request, array $viewData): ResponseInterface
    {
        if ($request->getHeaderLine('HX-Request') === 'true' && $request->getHeaderLine('HX-Boosted') !== 'true') {
            $tpl = $this->twig->load('engine/detail.twig');
            if ($tpl->hasBlock('content', $viewData)) {
                return $this->htmlResponse($tpl->renderBlock('content', $viewData));
            }
        }

        return $this->htmlResponse($this->twig->render('engine/detail.twig', $viewData));
    }

    private function resolveSession(ServerRequestInterface $request): ?SessionInterface
    {
        if ($this->session !== null) {
            return $this->session;
        }
        $attr = $request->getAttribute('session');

        return $attr instanceof SessionInterface ? $attr : null;
    }
}
