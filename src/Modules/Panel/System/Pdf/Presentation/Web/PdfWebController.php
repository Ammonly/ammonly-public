<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Panel\System\Pdf\Application\Service\PdfTemplateApplicationService;
use App\Modules\Panel\System\Pdf\Infrastructure\Security\PdfCssAndUriSanitizer;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Web Controller for Streaming and Downloading Generated PDF Documents and Template Builder.
 */
readonly class PdfWebController
{
    private const string HEADER_CACHE_NO_STORE = 'no-store, no-cache, must-revalidate, max-age=0';
    private const string ROUTE_PDF_TEMPLATES_PREFIX = '/pdf-templates/';

    private PdfWebAccessGuard $accessGuard;
    private ?PermissionGuard $effectiveGuard;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private PdfGeneratorServiceInterface $generator,
        private ?TwigEnvironment $twig = null,
        private ?PdfTemplateApplicationService $templateService = null,
        ?UniversalCrudServiceInterface $crudService = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?PermissionGuard $permissionGuard = null,
        ?AdminTierContextServiceInterface $tierContext = null,
        ?TranslatorInterface $translator = null,
    ) {
        $this->effectiveGuard = $permissionGuard
            ?? ($crudService instanceof UniversalCrudService ? $crudService->getGuard() : null);
        $this->accessGuard = new PdfWebAccessGuard(
            $this->responseFactory,
            $this->templateService,
            $crudService,
            $this->contextFactory,
            $permissionGuard,
            $tierContext,
            $translator
        );
    }

    public function download(ServerRequestInterface $request, int $templateId, int $recordId): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        $module = strtolower(trim((string) ($queryParams['module'] ?? 'tickets')));
        $customFilename = !empty($queryParams['filename']) ? (string) $queryParams['filename'] : null;

        $permError = $this->accessGuard->checkExportPermission(
            $request,
            $module,
            [$recordId],
            ['export_pdf'],
            $templateId
        );

        return $permError ?? $this->generateDownloadResponse(
            $templateId,
            $module,
            $recordId,
            $customFilename,
            $this->resolveRequestContext($request)
        );
    }

    public function exportRecord(ServerRequestInterface $request, string $moduleName, int $recordId): ResponseInterface
    {
        $module = strtolower(trim($moduleName));
        $permError = $this->accessGuard->checkExportPermission($request, $module, [$recordId], ['export_pdf']);
        if ($permError !== null) {
            return $permError;
        }

        $templates = $this->templateService?->listActiveTemplatesForModule($module) ?? [];
        $allowedTemplate = null;
        foreach ($templates as $candidate) {
            if ($candidate->templateScope === 'list') {
                continue;
            }
            $tplError = $this->accessGuard->checkExportPermission(
                $request,
                $module,
                [$recordId],
                ['export_pdf'],
                $candidate->id
            );
            if ($tplError === null) {
                $allowedTemplate = $candidate;
                break;
            }
        }
        if ($allowedTemplate === null) {
            return $this->accessGuard->plainTextResponse(
                $templates === []
                    ? "No active PDF template found for module '{$module}'."
                    : "Access denied to PDF templates for module '{$module}'.",
                $templates === [] ? 404 : 403
            );
        }

        $queryParams = $request->getQueryParams();
        $customFilename = !empty($queryParams['filename']) ? (string) $queryParams['filename'] : null;

        return $this->generateDownloadResponse(
            $allowedTemplate->id,
            $module,
            $recordId,
            $customFilename,
            $this->resolveRequestContext($request)
        );
    }

    /** Handles POST /pdf/bulk-download */
    public function bulkDownload(ServerRequestInterface $request): ResponseInterface
    {
        $body = RequestValidationService::extractBody($request);
        $templateId = (int) ($body['template_id'] ?? 0);
        $module = strtolower(trim((string) ($body['module_name'] ?? 'tickets')));
        $rawIds = (string) ($body['record_ids'] ?? '');
        $recordIds = array_values(array_filter(
            array_map('intval', explode(',', $rawIds)),
            static fn(int $id): bool => $id > 0
        ));

        $template = $templateId > 0 ? $this->templateService?->findTemplate($templateId) : null;
        $maxRecords = ($template !== null && $template->templateScope === 'list') ? 500 : 50;

        if ($templateId <= 0 || $recordIds === [] || count($recordIds) > $maxRecords) {
            $msg = $this->accessGuard->translate(
                'pdf.error.invalid_bulk_params',
                'Invalid bulk download parameters.'
            );

            return $this->accessGuard->plainTextResponse($msg, count($recordIds) > $maxRecords ? 422 : 400);
        }

        $permError = $this->accessGuard->checkExportPermission(
            $request,
            $module,
            $recordIds,
            ['export_pdf', 'bulk_pdf'],
            $templateId
        );

        return $permError ?? $this->generateBulkResponse(
            $templateId,
            $module,
            $recordIds,
            $this->resolveRequestContext($request)
        );
    }

    /** Handles GET /pdf/builder/{templateId} and /pdf/templates/builder/{templateId} */
    public function builder(int $templateId, ?ServerRequestInterface $request = null): ResponseInterface
    {
        if ($this->twig === null) {
            return $this->accessGuard->plainTextResponse('Twig template engine is not configured.', 500);
        }

        [, $tierQuerySuffix, $template, $accessErr] = $this->accessGuard->resolveAuthorizedTemplate(
            $request,
            $templateId,
            false
        );
        if ($accessErr !== null || $template === null) {
            return $accessErr ?? $this->accessGuard->plainTextResponse(PdfWebAccessGuard::MSG_TPL_NOT_FOUND, 404);
        }

        $defaultReturn = self::ROUTE_PDF_TEMPLATES_PREFIX . $templateId . $tierQuerySuffix;
        $rawReturn = (string) ($request?->getQueryParams()['return_url'] ?? $defaultReturn);
        $html = $this->twig->render('modules/pdf_templates/builder.twig', [
            'template'   => $template,
            'is_email'   => false,
            'save_url'   => '/pdf/templates/save-blocks/' . $templateId . $tierQuerySuffix,
            'return_url' => SafeRedirectPathNormalizer::normalize($rawReturn, $defaultReturn),
        ]);

        $response = $this->responseFactory->createResponse(200)->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);

        return $response;
    }

    /** Handles POST /pdf/templates/save-blocks/{templateId} */
    public function saveBlocks(ServerRequestInterface $request, int $templateId): ResponseInterface
    {
        [$prefixOverride, $tierQuerySuffix, $template, $accessErr] = $this->accessGuard->resolveAuthorizedTemplate(
            $request,
            $templateId,
            true
        );
        if ($accessErr !== null || $template === null || $this->templateService === null) {
            return $accessErr ?? $this->accessGuard->plainTextResponse(PdfWebAccessGuard::MSG_TPL_NOT_FOUND, 404);
        }

        $data = RequestValidationService::extractBody($request);
        $rawBlocks = (string) ($data['blocks_json'] ?? '');
        $cssStyles = $this->sanitizeCss((string) ($data['css_styles'] ?? ''));

        $compiler = new TemplateCompilerService();
        $compiledHtml = $rawBlocks !== '' ? $compiler->compileBlocks($rawBlocks) : '';
        if ($compiledHtml === '' && isset($data['body_html'])) {
            $compiledHtml = HtmlSanitizerService::sanitizeRichText((string) $data['body_html']);
        }

        $this->templateService->saveDesignerBlocks(
            $templateId,
            $rawBlocks !== '' ? $rawBlocks : null,
            $compiledHtml,
            $cssStyles !== '' ? $cssStyles : null,
            $prefixOverride
        );

        $fallbackReturn = self::ROUTE_PDF_TEMPLATES_PREFIX . $templateId . $tierQuerySuffix;
        $rawReturn = (string) ($data['return_url'] ?? $fallbackReturn);

        return $this->responseFactory->createResponse(302)
            ->withHeader('Location', SafeRedirectPathNormalizer::normalize($rawReturn, $fallbackReturn))
            ->withHeader('Cache-Control', self::HEADER_CACHE_NO_STORE);
    }

    private function generateDownloadResponse(
        int $templateId,
        string $module,
        int $recordId,
        ?string $customFilename = null,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        try {
            $hasCustom = $customFilename !== null && $customFilename !== '';
            $options = [
                'permission_context' => $ctx,
                'permission_guard'   => $this->effectiveGuard,
            ];
            if ($hasCustom) {
                $options['filename'] = $this->sanitizeFilename($customFilename);
            }
            $userMeta = ($ctx !== null && $ctx->actorUserId > 0) ? ['id' => $ctx->actorUserId] : null;
            $pdf = $this->generator->generateForRecord($templateId, $module, $recordId, $userMeta, $options);
            $rawName = $hasCustom ? $customFilename : (string) ($pdf['filename'] ?? 'document.pdf');

            return $this->createPdfStreamResponse((string) $pdf['content'], $this->sanitizeFilename($rawName));
        } catch (Exception $e) {
            error_log('[PdfWebController] Error generating PDF document: ' . $e->getMessage());
            $msg = $this->accessGuard->translate(
                'pdf.error.generation_failed',
                'An error occurred while generating the PDF document.'
            );

            return $this->accessGuard->plainTextResponse($msg, 500);
        }
    }

    /** @param list<int> $recordIds */
    private function generateBulkResponse(
        int $templateId,
        string $module,
        array $recordIds,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        try {
            $pdf = $this->generator->generateBulk($templateId, $module, $recordIds, null, [
                'permission_context' => $ctx,
                'permission_guard'   => $this->effectiveGuard,
            ]);

            return $this->createPdfStreamResponse(
                (string) $pdf['content'],
                $this->sanitizeFilename((string) ($pdf['filename'] ?? 'bulk_export.pdf'))
            );
        } catch (Exception $e) {
            error_log('[PdfWebController] Error generating bulk PDF document: ' . $e->getMessage());
            $msg = $this->accessGuard->translate(
                'pdf.error.bulk_generation_failed',
                'An error occurred while generating the bulk PDF document.'
            );

            return $this->accessGuard->plainTextResponse($msg, 500);
        }
    }

    private function resolveRequestContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }

    private function createPdfStreamResponse(string $content, string $safeFilename): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', ContentDispositionHeader::attachment($safeFilename))
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Cache-Control', self::HEADER_CACHE_NO_STORE);
        $response->getBody()->write($content);

        return $response;
    }

    private function sanitizeFilename(string $rawFilename, string $fallback = 'document.pdf'): string
    {
        $base = basename(str_replace('\\', '/', trim($rawFilename)));
        $clean = trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? '', '._-');
        if ($clean === '') {
            return $fallback;
        }

        return str_ends_with(strtolower($clean), '.pdf') ? $clean : $clean . '.pdf';
    }

    private function sanitizeCss(string $css): string
    {
        return PdfCssAndUriSanitizer::sanitizeCss($css);
    }
}
