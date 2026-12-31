<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\TemplateVariableResolver;
use App\Core\Template\Application\Service\TemplateVariableResolverInterface;
use App\Modules\Panel\System\Pdf\Application\Service\PdfFilenameGenerator;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorService;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Panel\System\Pdf\Application\Service\PdfTemplateApplicationService;
use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplate;
use App\Modules\Panel\System\Pdf\Presentation\Web\PdfWebAccessGuard;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX Controller for Interactive PDF Modals and Live Previews,
 * sharing `PdfWebAccessGuard` enforcement (`export_pdf` / `bulk_pdf` actions, template affinity & `canRecord`).
 */
final readonly class PdfHtmxController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string PREVIEW_CSP
        = "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; font-src 'self' data:";

    private PdfFilenameGenerator $filenameGenerator;
    private PdfWebAccessGuard $accessGuard;

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private PdfTemplateApplicationService $templateService,
        private PdfGeneratorServiceInterface $generator,
        private ?TemplateVariableResolverInterface $resolver = null,
        ?PdfFilenameGenerator $filenameGenerator = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudServiceInterface $crudService = null,
    ) {
        $this->filenameGenerator = $filenameGenerator ?? new PdfFilenameGenerator();
        $this->accessGuard = new PdfWebAccessGuard(
            $this->responseFactory,
            $this->templateService,
            $this->crudService,
            $this->contextFactory,
            $this->permissionGuard
        );
    }

    /**
     * Renders modal dialog for single record PDF print/export.
     */
    public function modalPrintRecord(
        string $moduleName,
        int $recordId,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $cleanModule = strtolower(trim($moduleName));
        [$ctx, $permErr] = $this->authorizePdfExport($request, $cleanModule, [$recordId], ['export_pdf']);
        if ($permErr !== null || $ctx === null || $request === null) {
            return $permErr ?? $this->responseFactory->createResponse(403);
        }
        $recordData = $this->resolveAuthorizedRecordData($ctx, $cleanModule, $recordId);
        if ($this->resolver !== null && $recordData === []) {
            return $this->responseFactory->createResponse(403);
        }

        $templates = array_values(array_filter(
            $this->accessGuard->filterReadableTemplates(
                $request,
                $cleanModule,
                $this->templateService->listActiveTemplatesForModule($cleanModule)
            ),
            static fn(PdfTemplate $tpl): bool => $tpl->templateScope !== 'list'
        ));
        $selectedTemplate = $templates !== [] ? $templates[0] : null;
        $action = (string) ($request->getQueryParams()['action'] ?? 'print');
        $suggestedFilename = $this->filenameGenerator->generate($cleanModule, $recordId, $recordData);

        $html = $this->twig->render('modules/pdf_templates/partials/modal_print_record.twig', [
            'module_name'        => $cleanModule,
            'record_id'          => $recordId,
            'templates'          => $templates,
            'selected_template'  => $selectedTemplate,
            'suggested_filename' => $suggestedFilename,
            'action'             => $action,
            'base_path'          => $this->resolveBasePath($request),
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Renders modal dialog for bulk DataGrid record PDF print/export.
     */
    public function modalBulkPdf(ServerRequestInterface $request, string $moduleName): ResponseInterface
    {
        $cleanModule = strtolower(trim($moduleName));
        $recordIdsParam = (string) ($request->getQueryParams()['record_ids'] ?? '');
        $recordIds = array_values(array_filter(array_map('intval', explode(',', $recordIdsParam))));
        [$ctx, $permErr] = $this->authorizePdfExport(
            $request,
            $cleanModule,
            $recordIds,
            ['export_pdf', 'bulk_pdf']
        );
        if ($permErr !== null || $ctx === null || !$this->areAllRecordsResolvable($ctx, $cleanModule, $recordIds)) {
            return $permErr ?? $this->responseFactory->createResponse(403);
        }

        $templates = array_values(array_filter(
            $this->accessGuard->filterReadableTemplates(
                $request,
                $cleanModule,
                $this->templateService->listActiveTemplatesForModule($cleanModule)
            ),
            static fn(PdfTemplate $tpl): bool => $tpl->templateScope !== 'record_only'
        ));
        $html = $this->twig->render('modules/pdf_templates/partials/modal_bulk_pdf.twig', [
            'module_name' => $cleanModule,
            'record_ids'  => implode(',', $recordIds),
            'count'       => count($recordIds),
            'templates'   => $templates,
            'base_path'   => $this->resolveBasePath($request),
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Streams inlined HTML preview into the modal iframe with sandboxed CSP and nosniff headers.
     */
    public function preview(ServerRequestInterface $request, int $templateId, int $recordId): ResponseInterface
    {
        $template = $this->templateService->findTemplate($templateId);
        $requestedModule = strtolower(trim((string) ($request->getQueryParams()['module'] ?? '')));
        $tplModule = $template !== null ? strtolower(trim($template->targetModule)) : '';
        $fallbackModule = ($tplModule !== '' && $tplModule !== 'global') ? $tplModule : '';
        $module = $requestedModule !== '' ? $requestedModule : $fallbackModule;
        [$ctx, $permErr] = $module === ''
            ? [null, $this->responseFactory->createResponse(403)]
            : $this->authorizePdfExport($request, $module, [$recordId], ['export_pdf'], $templateId);
        if ($permErr !== null || $ctx === null || !$this->areAllRecordsResolvable($ctx, $module, [$recordId])) {
            return $permErr ?? $this->responseFactory->createResponse(403);
        }

        $previewHtml = $this->generator instanceof PdfGeneratorService
            ? $this->generator->renderHtmlPreview($templateId, $module, $recordId, null, [
                'permission_context' => $ctx,
                'permission_guard'   => $this->permissionGuard,
            ])
            : $this->generator->renderHtmlPreview($templateId, $module, $recordId);

        return $this->htmlResponse($previewHtml)
            ->withHeader('Content-Security-Policy', self::PREVIEW_CSP)
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @param list<int>    $recordIds
     * @param list<string> $actions
     * @return array{0: ?PermissionContext, 1: ?ResponseInterface}
     */
    private function authorizePdfExport(
        ?ServerRequestInterface $request,
        string $module,
        array $recordIds,
        array $actions,
        ?int $templateId = null,
    ): array {
        $ctx = $this->authenticateContext($request);
        if ($request === null || $ctx === null) {
            return [null, $this->responseFactory->createResponse(403)];
        }
        $err = $this->accessGuard->checkExportPermission($request, $module, $recordIds, $actions, $templateId);

        return $err !== null ? [null, $err] : [$ctx, null];
    }

    /** @param list<int> $recordIds */
    private function areAllRecordsResolvable(PermissionContext $ctx, string $module, array $recordIds): bool
    {
        if ($this->resolver === null) {
            return true;
        }
        foreach ($recordIds as $rid) {
            if ($this->resolveAuthorizedRecordData($ctx, $module, $rid) === []) {
                return false;
            }
        }

        return true;
    }

    private function htmlResponse(string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    private function authenticateContext(?ServerRequestInterface $request): ?PermissionContext
    {
        if ($this->contextFactory === null || $request === null) {
            return null;
        }
        $attr = $request->getAttribute('permission_context');
        $ctx = $attr instanceof PermissionContext
            ? $attr
            : $this->contextFactory->createFromRequest($request);

        return $ctx->isAuthenticated() ? $ctx : null;
    }

    /** @return array<string, mixed> */
    private function resolveAuthorizedRecordData(PermissionContext $ctx, string $moduleName, int $recordId): array
    {
        if ($this->resolver === null || $this->permissionGuard === null) {
            return [];
        }
        $resolved = $this->resolver instanceof TemplateVariableResolver
            ? $this->resolver->resolveContext($moduleName, $recordId, [], null, $ctx, $this->permissionGuard)
            : $this->resolver->resolveContext($moduleName, $recordId);

        return (array) ($resolved['record'] ?? []);
    }

    private function resolveBasePath(?ServerRequestInterface $request): string
    {
        if ($request !== null) {
            $attr = $request->getAttribute('base_path');
            if (is_string($attr) && $attr !== '') {
                return rtrim($attr, '/');
            }
        }
        $global = $this->twig->getGlobals()['base_path'] ?? '';

        return is_string($global) ? rtrim($global, '/') : '';
    }
}
