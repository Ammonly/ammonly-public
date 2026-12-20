<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Application\Contract\AnalyticalReportEngineInterface;
use App\Core\AnalyticalReports\Application\Contract\AnalyticalReportExportServiceInterface;
use App\Core\AnalyticalReports\Application\Service\AnalyticalReportEngine;
use App\Core\AnalyticalReports\Application\Service\AnalyticalReportHtmlRenderer;
use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportException;
use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportNotFoundException;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Http\Application\Service\FileDownloadService;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Web & HTMX Controller serving Analytical Reports catalog, HTML/JSON previews,
 * and native CSV / OpenXML XLSX file exports.
 *
 * @package App\Core\AnalyticalReports\Presentation\Web
 */
final readonly class AnalyticalReportsWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string CONTENT_TYPE_JSON = 'application/json; charset=utf-8';
    private const string PAGE_TEMPLATE = 'analytical_reports/page.twig';
    private const string CLOSE_DIV = '</div>';

    public function __construct(
        private AnalyticalReportEngineInterface $reportEngine,
        private AnalyticalReportExportServiceInterface $exportService,
        private ResponseFactoryInterface $responseFactory,
        private ?TwigEnvironment $twig = null,
        private string $tierName = '',
        private ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * Lists accessible analytical reports (HTML catalog or JSON when `?format=json`).
     */
    public function actionIndex(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->responseFactory->createResponse(403);
        }

        $reports = $this->reportEngine->listAccessibleReports($context);
        if ($this->wantsJson($request)) {
            $items = array_map(
                static fn(AnalyticalReportDefinition $r): array => [
                    'key'           => $r->key,
                    'title'         => $r->title,
                    'description'   => $r->description,
                    'category'      => $r->category,
                    'source_module' => $r->sourceModule,
                ],
                $reports,
            );

            return $this->jsonResponse(['status' => true, 'data' => $items], 200);
        }

        $basePath = $this->resolveBasePath($request);
        $html = ($this->canUseShellLayout($request) && $this->twig !== null)
            ? $this->twig->render(self::PAGE_TEMPLATE, [
                'view_mode'      => 'catalog',
                'reports'        => $reports,
                'base_path'      => $basePath,
                'current_module' => 'reports',
                'view_type'      => 'reports',
            ])
            : $this->renderCatalogHtml($reports, $basePath, $context);

        return $this->htmlResponse($html, 200);
    }

    /**
     * Renders tabular HTML or JSON preview for a parameterized analytical report.
     */
    public function actionPreview(
        ServerRequestInterface $request,
        string $reportKey,
        PermissionContext $context,
    ): ResponseInterface {
        $params = $request->getQueryParams();
        try {
            if ($this->wantsJson($request)) {
                $payload = $this->reportEngine->previewJson($reportKey, $params, $context);
                $response = $this->jsonResponse(['status' => true, 'data' => $payload], 200);
            } else {
                $basePath = $this->resolveBasePath($request);
                if ($this->canUseShellLayout($request) && $this->twig !== null) {
                    $result = $this->reportEngine->execute($reportKey, $params, $context);
                    $html = $this->twig->render(self::PAGE_TEMPLATE, [
                        'view_mode'      => 'preview',
                        'result'         => $result,
                        'export_qs'      => AnalyticalReportHtmlRenderer::buildExportQueryString(
                            $result->appliedParameters
                        ),
                        'base_path'      => $basePath,
                        'current_module' => 'reports',
                        'view_type'      => 'reports',
                    ]);
                } else {
                    $html = $this->reportEngine instanceof AnalyticalReportEngine
                        ? $this->reportEngine->previewHtml($reportKey, $params, $context, $basePath)
                        : $this->reportEngine->previewHtml($reportKey, $params, $context);
                }
                $response = $this->htmlResponse($html, 200);
            }
        } catch (PermissionDeniedException|AnalyticalReportNotFoundException|AnalyticalReportException $e) {
            $response = $this->mapDomainException($request, $e);
        }

        return $response;
    }

    /**
     * Executes and downloads a report in CSV (`?format=csv`) or XLSX (`?format=xlsx`) format.
     */
    public function actionExport(
        ServerRequestInterface $request,
        string $reportKey,
        PermissionContext $context,
    ): ResponseInterface {
        $query = $request->getQueryParams();
        $format = isset($query['format']) && is_string($query['format']) ? $query['format'] : 'xlsx';

        try {
            if ($this->reportEngine instanceof AnalyticalReportEngine) {
                $this->reportEngine->assertExportAllowed($reportKey, $context);
            }
            $exportFile = $this->exportService->exportByKey($reportKey, $query, $format, $context);
            $downloadService = new FileDownloadService(responseFactory: $this->responseFactory);
            $response = $downloadService->sendTempFile(
                $exportFile->filePath,
                $exportFile->fileName,
                $exportFile->mimeType,
            ) ?? $this->errorResponse($request, $this->tr('Failed to stream generated report export.'), 500);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
        } catch (PermissionDeniedException|AnalyticalReportNotFoundException|AnalyticalReportException $e) {
            $response = $this->mapDomainException($request, $e);
        }

        return $response;
    }

    private function mapDomainException(ServerRequestInterface $request, Exception $e): ResponseInterface
    {
        [$message, $status] = match (true) {
            $e instanceof PermissionDeniedException => [$this->tr('Access denied.'), 403],
            $e instanceof AnalyticalReportNotFoundException => [$this->tr('Analytical report not found.'), 404],
            default => [$this->tr('Invalid report request.'), 422],
        };

        return $this->errorResponse($request, $message, $status);
    }

    private function wantsJson(ServerRequestInterface $request): bool
    {
        $query = $request->getQueryParams();
        $format = strtolower(trim((string) ($query['format'] ?? '')));

        return $format === 'json' || str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json');
    }

    /**
     * @param list<AnalyticalReportDefinition> $reports
     */
    private function renderCatalogHtml(
        array $reports,
        string $basePath = '',
        ?PermissionContext $context = null,
    ): string {
        if ($reports === []) {
            $emptyLabel = htmlspecialchars($this->tr('No analytical reports available.'), ENT_QUOTES, 'UTF-8');

            return '<div class="card p-4 text-center text-secondary">' . $emptyLabel . self::CLOSE_DIV;
        }

        $cleanBase = rtrim($basePath, '/');
        $escapedBase = htmlspecialchars($cleanBase, ENT_QUOTES, 'UTF-8');
        $itemsHtml = '';
        foreach ($reports as $r) {
            $key = htmlspecialchars($r->key, ENT_QUOTES, 'UTF-8');
            $title = htmlspecialchars($this->tr($r->title), ENT_QUOTES, 'UTF-8');
            $cat = htmlspecialchars($this->tr($r->category), ENT_QUOTES, 'UTF-8');
            $desc = $r->description !== ''
                ? '<div class="text-secondary fs-7 mt-0.5">'
                    . htmlspecialchars($this->tr($r->description), ENT_QUOTES, 'UTF-8') . self::CLOSE_DIV
                : '';
            $canExport = $context === null
                || !($this->reportEngine instanceof AnalyticalReportEngine)
                || $this->reportEngine->canExportReport($r, $context);
            $exportButtons = $canExport
                ? sprintf(
                    '<div class="btn-group btn-group-sm flex-shrink-0">'
                    . '<a href="%s/reports/%s/export?format=csv" class="btn btn-outline-secondary">CSV</a>'
                    . '<a href="%s/reports/%s/export?format=xlsx" class="btn btn-outline-primary">XLSX</a>'
                    . self::CLOSE_DIV,
                    $escapedBase,
                    $key,
                    $escapedBase,
                    $key,
                )
                : '';
            $itemsHtml .= sprintf(
                '<li class="list-group-item d-flex justify-content-between align-items-center gap-3">'
                . '<div><div><span class="badge bg-secondary-subtle text-secondary-emphasis me-2">%s</span>'
                . '<a href="%s/reports/%s" class="fw-semibold">%s</a>' . self::CLOSE_DIV . '%s' . self::CLOSE_DIV
                . '%s</li>',
                $cat,
                $escapedBase,
                $key,
                $title,
                $desc,
                $exportButtons,
            );
        }

        $headerTitle = htmlspecialchars($this->tr('Analytical Reports'), ENT_QUOTES, 'UTF-8');

        return '<div class="card shadow-sm"><div class="card-header"><h3 class="card-title m-0">'
            . $headerTitle . '</h3></div><ul class="list-group list-group-flush">' . $itemsHtml . '</ul></div>';
    }

    private function tr(string $label, string $category = 'app'): string
    {
        if ($label === '' || $this->translator === null) {
            return $label;
        }
        try {
            $translated = $this->translator->translate($label, [], $category);

            return $translated !== '' ? $translated : $label;
        } catch (Exception) {
            return $label;
        }
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('base_path');
        $global = $this->twig?->getGlobals()['base_path'] ?? '';
        $explicit = is_string($global) ? $global : '';
        if (is_string($attr) && $attr !== '') {
            $explicit = $attr;
        }
        if ($explicit !== '') {
            return rtrim($explicit, '/');
        }

        $slug = '';
        if (preg_match('#^/([a-z][a-z0-9_-]*)/(?:htmx/)?reports(?:/|$)#', $request->getUri()->getPath(), $m) === 1) {
            $slug = $m[1];
        } elseif ($this->tierName !== '' && $this->twig !== null) {
            $slug = $this->tierName;
        }
        $tier = $slug !== '' ? AppTier::tryFrom($slug) : null;
        if ($tier !== null) {
            return $tier->isControlPlane() ? '' : ('/' . $tier->folderName());
        }
        $desc = $slug !== '' ? TierRegistry::descriptor($slug) : null;

        return ($desc !== null && $desc->name !== 'panel') ? rtrim($desc->route, '/') : '';
    }

    private function canUseShellLayout(ServerRequestInterface $request): bool
    {
        $isPartialHtmx = $request->getHeaderLine('HX-Request') === 'true'
            && $request->getHeaderLine('HX-Boosted') !== 'true';

        return $this->twig !== null
            && !$isPartialHtmx
            && !str_starts_with($request->getUri()->getPath(), '/htmx/')
            && $this->twig->getLoader()->exists(self::PAGE_TEMPLATE)
            && $this->twig->getLoader()->exists('layouts/admin_main.twig');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(array $payload, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE));

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_JSON);
    }

    private function htmlResponse(string $html, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }

    private function errorResponse(ServerRequestInterface $request, string $message, int $status): ResponseInterface
    {
        if ($this->wantsJson($request)) {
            return $this->jsonResponse(['status' => false, 'message' => $message], $status);
        }

        $escaped = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        return $this->htmlResponse('<div class="alert alert-danger m-3">' . $escaped . '</div>', $status);
    }
}
