<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\TemplateVariableResolver;
use App\Core\Template\Application\Service\TemplateVariableResolverInterface;
use App\Modules\Pdf\Application\Service\PdfFilenameGenerator;
use App\Modules\Pdf\Application\Service\PdfGeneratorService;
use App\Modules\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX Controller for Interactive PDF Modals and Live Previews.
 *
 * @package App\Modules\Pdf\Presentation\Htmx
 */
final readonly class PdfHtmxController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string PREVIEW_CSP
        = "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; font-src 'self' data:";

    private PdfFilenameGenerator $filenameGenerator;

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private PdfTemplateRepositoryInterface $repository,
        private PdfGeneratorServiceInterface $generator,
        private ?TemplateVariableResolverInterface $resolver = null,
        ?PdfFilenameGenerator $filenameGenerator = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?UniversalCrudService $crudService = null,
    ) {
        $this->filenameGenerator = $filenameGenerator ?? new PdfFilenameGenerator();
    }

    /**
     * Renders modal dialog for single record PDF print/export.
     */
    public function modalPrintRecord(
        string $moduleName,
        int $recordId,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctx = $this->authenticateContext($request);
        if ($ctx === null) {
            return $this->responseFactory->createResponse(403);
        }

        $recordData = $this->resolveAuthorizedRecordData($ctx, $moduleName, $recordId);
        if (!$this->isRecordAuthorized($ctx, $moduleName, $recordId, $recordData)) {
            return $this->responseFactory->createResponse(403);
        }

        $templates = $this->repository->findAllActiveByModule($moduleName);
        $selectedTemplate = $templates !== [] ? $templates[0] : null;
        $queryParams = $request !== null ? $request->getQueryParams() : [];
        $action = (string) ($queryParams['action'] ?? 'print');
        $suggestedFilename = $this->filenameGenerator->generate($moduleName, $recordId, $recordData);

        $html = $this->twig->render('modules/pdf_templates/partials/modal_print_record.twig', [
            'module_name'        => $moduleName,
            'record_id'          => $recordId,
            'templates'          => $templates,
            'selected_template'  => $selectedTemplate,
            'suggested_filename' => $suggestedFilename,
            'action'             => $action,
            'base_path'          => $this->resolveBasePath($request),
        ]);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    /**
     * Renders modal dialog for bulk DataGrid record PDF print/export.
     */
    public function modalBulkPdf(ServerRequestInterface $request, string $moduleName): ResponseInterface
    {
        $ctx = $this->authenticateContext($request);
        if ($ctx === null) {
            return $this->responseFactory->createResponse(403);
        }

        $queryParams = $request->getQueryParams();
        $recordIdsParam = (string) ($queryParams['record_ids'] ?? '');
        $recordIds = array_values(array_filter(array_map('intval', explode(',', $recordIdsParam))));

        foreach ($recordIds as $rid) {
            $itemRecord = $this->resolveAuthorizedRecordData($ctx, $moduleName, $rid);
            if (!$this->isRecordAuthorized($ctx, $moduleName, $rid, $itemRecord)) {
                return $this->responseFactory->createResponse(403);
            }
        }

        $templates = $this->repository->findAllActiveByModule($moduleName);
        $html = $this->twig->render('modules/pdf_templates/partials/modal_bulk_pdf.twig', [
            'module_name' => $moduleName,
            'record_ids'  => implode(',', $recordIds),
            'count'       => count($recordIds),
            'templates'   => $templates,
            'base_path'   => $this->resolveBasePath($request),
        ]);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    /**
     * Streams inlined HTML preview into the modal iframe with sandboxed CSP and nosniff headers.
     */
    public function preview(ServerRequestInterface $request, int $templateId, int $recordId): ResponseInterface
    {
        $ctx = $this->authenticateContext($request);
        if ($ctx === null) {
            return $this->responseFactory->createResponse(403);
        }

        $queryParams = $request->getQueryParams();
        $template = $this->repository->findById($templateId);
        $module = ($template !== null && $template->targetModule !== '')
            ? $template->targetModule
            : (string) ($queryParams['module'] ?? 'tickets');

        $itemRecord = $this->resolveAuthorizedRecordData($ctx, $module, $recordId);
        if (!$this->isRecordAuthorized($ctx, $module, $recordId, $itemRecord)) {
            return $this->responseFactory->createResponse(403);
        }

        $previewHtml = $this->generator instanceof PdfGeneratorService
            ? $this->generator->renderHtmlPreview($templateId, $module, $recordId, null, [
                'permission_context' => $ctx,
                'permission_guard'   => $this->permissionGuard,
            ])
            : $this->generator->renderHtmlPreview($templateId, $module, $recordId);
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML)
            ->withHeader('Content-Security-Policy', self::PREVIEW_CSP)
            ->withHeader('X-Content-Type-Options', 'nosniff');
        $response->getBody()->write($previewHtml);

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
        if ($this->resolver === null) {
            return [];
        }
        $guard = $this->permissionGuard ?? new PermissionGuard();
        $resolved = $this->resolver instanceof TemplateVariableResolver
            ? $this->resolver->resolveContext($moduleName, $recordId, [], null, $ctx, $guard)
            : $this->resolver->resolveContext($moduleName, $recordId);

        return (array) ($resolved['record'] ?? []);
    }

    /** @param array<string, mixed> $recordData */
    private function isRecordAuthorized(
        PermissionContext $ctx,
        string $moduleName,
        int $recordId,
        array $recordData
    ): bool {
        if ($this->resolver !== null && $recordData === []) {
            return false;
        }
        if ($this->crudService !== null && !$this->crudService->canAccessRecord($moduleName, $recordId, $ctx, 'read')) {
            return false;
        }
        $guard = $this->permissionGuard ?? new PermissionGuard();
        $effective = $recordData !== [] ? $recordData : ['id' => $recordId];
        $effective['module'] = $moduleName;
        $effective['module_name'] = $moduleName;

        return $guard->canRecord($ctx, $effective, 'read');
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
