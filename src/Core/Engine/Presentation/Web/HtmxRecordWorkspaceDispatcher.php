<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\RecordTab\RecordTabRegistry;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\SectionMetadata;
use App\Core\Engine\Presentation\Web\Support\RecordEditPermissionGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * HTMX dispatcher for Unified Record Workspace asynchronous interactions:
 * - Lazy 360 Record Tab loading: `GET /htmx/engine/{module}/{id}/tab/{tabSlug}`
 * - Zero-context-loss Inline Section Edit: `GET /htmx/engine/{module}/{id}/section-form/{sectionId}`
 */
final readonly class HtmxRecordWorkspaceDispatcher
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';

    public function __construct(
        private HtmxEngineRequestHandler $parent,
    ) {
    }

    public function route(ServerRequestInterface $request, PermissionContext $context): ?ResponseInterface
    {
        $path = $this->parent->getPath();
        $isGet = strtoupper($request->getMethod()) === 'GET';
        $m = [];

        return match (true) {
            preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/tab/([a-zA-Z0-9_-]+)$#', $path, $m) === 1
                => $isGet ? $this->renderLazyTab(
                    $request, HtmxEngineDispatchHandler::normalizeModuleSlug($m[1]), (int) $m[2], $m[3], $context
                ) : $this->methodNotAllowedResponse(),
            preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/(\d+)/section-form/(\d+)$#', $path, $m) === 1
                => $isGet ? $this->renderInlineSectionForm(
                    $request, HtmxEngineDispatchHandler::normalizeModuleSlug($m[1]), (int) $m[2], (int) $m[3], $context
                ) : $this->methodNotAllowedResponse(),
            preg_match('#^/htmx/engine/([a-zA-Z0-9_-]+)/bulk-edit-form$#', $path, $m) === 1
                => $isGet ? $this->renderBulkEditForm(
                    $request, HtmxEngineDispatchHandler::normalizeModuleSlug($m[1]), $context
                ) : $this->methodNotAllowedResponse(),
            default => null,
        };
    }

    private function renderBulkEditForm(
        ServerRequestInterface $request,
        string $moduleName,
        PermissionContext $context,
    ): ResponseInterface {
        $preflightError = $this->validatePreflight($context);
        if ($preflightError !== null) {
            return $preflightError;
        }

        try {
            $twig = $this->parent->getTwig();
            $engineApi = $this->parent->getEngineApi();
            $moduleContext = $engineApi->fetchModuleContext($moduleName, $context, true);
            $module = $moduleContext['module'] ?? null;
            if ($twig === null || !$module instanceof ModuleMetadata || !$module->isWritable()) {
                throw new PermissionDeniedException('Module does not support bulk editing.');
            }
            $guard = $engineApi->getCrudService()->getPermissionGuard();
            if (
                !$guard->canView($context, 'list', $moduleName)
                || (!$guard->canAction($context, 'edit', $moduleName)
                    && !$guard->canAction($context, 'bulk_edit', $moduleName))
            ) {
                throw new PermissionDeniedException('Missing bulk edit action capability.');
            }
            $extras = $engineApi->fetchTemplateExtras($module, $moduleName);

            return $this->htmlResponse($twig->render('engine/partials/modal_bulk_edit_body.twig', array_merge(
                $moduleContext,
                $extras,
                [
                    'module'          => $module,
                    'current_user_id' => $context->actorUserId,
                    'base_path'       => $this->resolveBasePath($request),
                ]
            )));
        } catch (ModuleNotFoundException | RecordNotFoundException | PermissionDeniedException $e) {
            return $this->mapDomainException($e);
        }
    }

    private function renderLazyTab(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        string $tabSlug,
        PermissionContext $context,
    ): ResponseInterface {
        $preflightError = $this->validatePreflight($context);
        if ($preflightError !== null) {
            return $preflightError;
        }

        try {
            $html = $this->buildLazyTabHtml($request, $moduleName, $recordId, $tabSlug, $context);

            return $html !== null ? $this->htmlResponse($html) : $this->parent->getFactory()->createResponse(404);
        } catch (ModuleNotFoundException | RecordNotFoundException | PermissionDeniedException $e) {
            return $this->mapDomainException($e);
        }
    }

    private function buildLazyTabHtml(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        string $tabSlug,
        PermissionContext $context,
    ): ?string {
        $twig = $this->parent->getTwig();
        $engineApi = $this->parent->getEngineApi();
        $moduleContext = $engineApi->fetchModuleContext($moduleName, $context, false);
        $record = $engineApi->fetchRecord($moduleName, $recordId, $context);
        $module = $moduleContext['module'] ?? null;
        if ($twig === null || !$module instanceof ModuleMetadata) {
            return null;
        }

        $guard = $engineApi->getCrudService()->getPermissionGuard();
        $tab = (new RecordTabRegistry($guard))->findTab($module, $tabSlug, 'detail', $context);
        if ($tab === null || $tab->partial === '') {
            return null;
        }

        $supportsEmails = $module->supportsEmailThread();
        $linkedEmails = $supportsEmails ? $engineApi->fetchLinkedEmailsForRecord($moduleName, $recordId, $context) : [];
        $ticketContext = $supportsEmails ? $engineApi->fetchTicketEmailContext($moduleName, $recordId, $context) : null;
        $mailboxes = $supportsEmails ? $engineApi->fetchActiveMailboxes($context) : [];
        $checklistState = !empty($moduleContext['has_checklist'])
            ? $engineApi->fetchChecklistDetailState(
                $moduleName,
                $recordId,
                $record,
                $moduleContext['fields'] ?? [],
                $context
            )
            : null;

        return $twig->render($tab->partial, array_merge($moduleContext, [
            'module'               => $module,
            'record'               => $record,
            'record_id'            => $recordId,
            'module_id'            => $recordId,
            'picklist_id'          => $recordId,
            'module_name'          => $module->name,
            'target_module_name'   => $tab->targetModuleName,
            'tab_target_field_key' => $tab->targetFieldKey,
            'tab_relation_1m_id'   => $tab->relation1mId,
            'tab_id'               => $tab->id,
            'tab_label'            => $tab->label,
            'tab_limit'            => $tab->limit,
            'is_first_tab'         => true,
            'view_mode'            => 'detail',
            'readonly'             => true,
            'linked_emails'        => $linkedEmails,
            'linked_email'         => $linkedEmails[0] ?? null,
            'ticket_context'       => $ticketContext,
            'mailboxes'            => $mailboxes,
            'checklist_state'      => $checklistState,
            'base_path'            => $this->resolveBasePath($request),
        ]));
    }

    private function renderInlineSectionForm(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        int $sectionId,
        PermissionContext $context,
    ): ResponseInterface {
        $preflightError = $this->validatePreflight($context);
        if ($preflightError !== null) {
            return $preflightError;
        }

        try {
            $html = $this->buildInlineSectionFormHtml($request, $moduleName, $recordId, $sectionId, $context);

            return $html !== null ? $this->htmlResponse($html) : $this->parent->getFactory()->createResponse(404);
        } catch (ModuleNotFoundException | RecordNotFoundException | PermissionDeniedException $e) {
            return $this->mapDomainException($e);
        }
    }

    private function buildInlineSectionFormHtml(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        int $sectionId,
        PermissionContext $context,
    ): ?string {
        $twig = $this->parent->getTwig();
        $engineApi = $this->parent->getEngineApi();
        $moduleContext = $engineApi->fetchModuleContext($moduleName, $context, true);
        $record = $engineApi->fetchRecord($moduleName, $recordId, $context);
        $module = $moduleContext['module'] ?? null;
        if (!$module instanceof ModuleMetadata || !$module->isWritable()) {
            throw new PermissionDeniedException('Module is read-only.');
        }

        $guard = $engineApi->getCrudService()->getPermissionGuard();
        if (!$guard->canAction($context, 'edit', $moduleName)) {
            throw new PermissionDeniedException('Missing edit action capability.');
        }
        $conn = $engineApi->getPdo();
        $prefix = (new TierPrefixResolver(pdo: $conn))->resolvePrefix();
        $editGuard = new RecordEditPermissionGuard($guard, $conn, $prefix);
        $editGuard->assertCanEditRecord($moduleName, $record, $context, $module);

        [$targetSection, $sectionFields] = $this->extractSectionAndFields(
            $sectionId,
            is_array($moduleContext['sections'] ?? null) ? $moduleContext['sections'] : [],
            is_array($moduleContext['fields'] ?? null) ? $moduleContext['fields'] : []
        );
        if ($twig === null || $targetSection === null) {
            return null;
        }

        $extras = $engineApi->fetchTemplateExtras($module, $moduleName);

        return $twig->render('engine/partials/record_section_inline_form.twig', array_merge(
            $moduleContext,
            $extras,
            [
                'module'          => $module,
                'record'          => $record,
                'record_id'       => $recordId,
                'section'         => $targetSection,
                'section_fields'  => $sectionFields,
                'current_user_id' => $context->actorUserId,
                'base_path'       => $this->resolveBasePath($request),
            ]
        ));
    }

    private function validatePreflight(PermissionContext $context): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->parent->getFactory()->createResponse(401);
        }

        return $this->parent->getTwig() === null ? $this->parent->getFactory()->createResponse(503) : null;
    }

    private function mapDomainException(\Throwable $e): ResponseInterface
    {
        $status = $e instanceof PermissionDeniedException ? 403 : 404;

        return $this->parent->getFactory()->createResponse($status);
    }

    private function methodNotAllowedResponse(): ResponseInterface
    {
        return $this->parent->getFactory()->createResponse(405)->withHeader('Allow', 'GET');
    }

    /**
     * @param array<int|string, mixed> $sections
     * @param array<int|string, mixed> $fields
     * @return array{0: ?SectionMetadata, 1: list<FieldMetadata>}
     */
    private function extractSectionAndFields(int $sectionId, array $sections, array $fields): array
    {
        $knownIds = [];
        $index = 0;
        $targetSection = null;
        $isFirst = false;

        foreach ($sections as $sec) {
            if ($sec instanceof SectionMetadata) {
                $knownIds[] = $sec->id;
                if ($sec->id === $sectionId) {
                    $targetSection = $sec;
                    $isFirst = ($index === 0);
                }
                ++$index;
            }
        }
        if ($targetSection === null) {
            return [null, []];
        }

        $typedFields = array_values(array_filter($fields, static fn(mixed $f): bool => $f instanceof FieldMetadata));
        $visible = $targetSection->getVisibleFields($typedFields, 'edit', $isFirst, $knownIds);

        return [$targetSection, array_values($visible)];
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('base_path');

        return is_string($attr) ? rtrim($attr, '/') : '';
    }

    private function htmlResponse(string $html): ResponseInterface
    {
        $response = $this->parent->getFactory()->createResponse(200)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
