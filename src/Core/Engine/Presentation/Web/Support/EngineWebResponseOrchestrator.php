<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asset\ModuleManifestAssetLookup;
use App\Core\Asset\TwigAssetExtension;
use App\Core\Content\Application\Service\MenuRouteContextResolver;
use App\Core\Content\Domain\Model\CmsMenuRouteNode;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\SafeHttpHeaderBuilder;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Tier\Domain\Service\TierRegistry;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Twig\TemplateWrapper;

/** Central HTML & Surface Response Orchestrator for all Engine and Module Workspaces. */
final readonly class EngineWebResponseOrchestrator
{
    public const string HEADER_SURFACE_REQUEST = 'X-Ammonly-Surface';
    public const string HEADER_SURFACE_RENDERED = 'X-Ammonly-Surface-Rendered';
    public const string HEADER_ASSETS = 'X-Ammonly-Assets';
    public const string HEADER_TITLE = 'X-Ammonly-Title';
    public const string HEADER_MENU_ID = 'X-Ammonly-Menu-Id';
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';
    private const string VARY_SURFACE = 'HX-Request, X-Ammonly-Surface';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private ?ViewTemplateResolverService $viewTemplateResolver = null,
    ) {
    }

    /**
     * @param array<string, mixed> $viewData
     */
    public function renderSurface(
        ServerRequestInterface $request, string $defaultTemplate, array $viewData,
        string $viewType = 'list', ?PermissionContext $context = null, string $contentType = self::HTML_CONTENT_TYPE,
    ): ResponseInterface {
        $menuRoute = $this->extractMenuRoute($request);
        [$template, $mergedData] = $this->prepareTemplateAndContext(
            $defaultTemplate, $viewData, $viewType, $menuRoute, $context
        );
        $this->enqueueActiveModuleAssets($mergedData, $context);

        $surface = $this->resolveRequestedSurface($request);
        if ($surface !== '') {
            return $surface === 'drawer'
                ? $this->renderDrawerSurface($template, $mergedData, $contentType)
                : $this->renderWorkspaceSurface($template, $mergedData, $menuRoute, $contentType);
        }
        if ($this->isLegacyHtmxDetailPartial($request, $viewType)) {
            $wrapper = $this->twig->load($template);
            if ($wrapper->hasBlock('content', $mergedData)) {
                return $this->htmlResponse($wrapper->renderBlock('content', $mergedData), $contentType);
            }
        }

        return $this->htmlResponse($this->twig->render($template, $mergedData), $contentType);
    }

    public function renderExceptionResponse(
        \Throwable $exception, ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null, string $basePath = '',
    ): ResponseInterface {
        $status = match (true) {
            $exception instanceof \App\Core\Engine\Domain\Exception\ModuleNotFoundException,
            $exception instanceof \App\Core\Engine\Domain\Exception\RecordNotFoundException => 404,
            $exception instanceof \App\Core\Engine\Domain\Exception\PermissionDeniedException => 403,
            $exception instanceof \App\Core\Instance\Domain\Exception\RemoteInstanceApiException
                => in_array($exception->getCode(), [401, 403, 404, 422, 503], true) ? $exception->getCode() : 503,
            default => 500,
        };

        return $this->renderErrorResponse($status, $exception, $request, $context, $basePath);
    }

    public function renderErrorResponse(
        int $status, \Throwable $exception, ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null, string $basePath = '',
    ): ResponseInterface {
        $isAjax = $this->isAjaxOrModalRequest($request);
        [$isLocked, $heading, $detail] = $this->classifyErrorMessage($status, $exception->getMessage());
        if ($isAjax || $request === null || !$this->twig->getLoader()->exists('engine/error_state.twig')) {
            return $this->buildRawOrAjaxErrorResponse($status, $isAjax, $isLocked, $detail);
        }
        $path = $request->getUri()->getPath();
        $defaultBase = $basePath !== '' ? $basePath : '/';
        $stripped = preg_replace('#/edit$#', '', $path) ?: $defaultBase;
        $fallbackUrl = $stripped !== $path ? $stripped : $defaultBase;
        $rendered = $this->renderSurface($request, 'engine/error_state.twig', [
            'status_code' => $status,
            'error_heading' => $heading,
            'error_detail' => $detail,
            'fallback_url' => $fallbackUrl,
            'fallback_label' => $stripped !== $path ? 'View Record' : 'Back to Workspace',
            'base_path' => $basePath,
        ], 'detail', $context);

        return $rendered->withStatus($status);
    }

    private function isAjaxOrModalRequest(?ServerRequestInterface $request): bool
    {
        if ($request === null) {
            return false;
        }
        return strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest'
            || $request->getHeaderLine('HX-Request') === 'true'
            || (($request->getQueryParams()['modal'] ?? '') === '1');
    }

    /** @return array{0: bool, 1: string, 2: string} */
    private function classifyErrorMessage(int $status, string $rawMessage): array
    {
        $msg = trim($rawMessage);
        $isLocked = str_contains($msg, 'RECORD_FISCALLY_FINALIZED')
            || str_contains($msg, 'RECORD_STATE_LOCKED')
            || str_contains($msg, 'is locked');
        $heading = match (true) {
            $status === 403 && $isLocked => 'Document Locked Against Editing',
            $status === 403 => 'Access Restricted',
            $status === 404 => 'Page or Record Not Found',
            default => 'Service Unavailable',
        };
        $detail = match (true) {
            $status === 403 && $isLocked => 'This document is approved/finalized and locked against direct editing.',
            $status === 403 => 'You do not have permission to perform this operation on the selected record.',
            $status === 404 => 'The requested record or page could not be found.',
            default => 'The requested operation is temporarily unavailable.',
        };

        return [$isLocked, $heading, $detail];
    }

    private function buildRawOrAjaxErrorResponse(
        int $status, bool $isAjax, bool $isLocked, string $detail
    ): ResponseInterface {
        $res = $this->responseFactory->createResponse($status);
        if (!$isAjax) {
            return $res;
        }
        $res = $res->withHeader('Content-Type', 'application/json; charset=UTF-8')
            ->withHeader('X-Ammonly-Error-Reason', $isLocked ? 'record_locked' : 'access_error');
        $res->getBody()->write((string) json_encode([
            'status' => false,
            'error' => ['code' => $status, 'reason' => $isLocked ? 'record_locked' : 'error', 'message' => $detail],
        ], JSON_UNESCAPED_UNICODE));

        return $res;
    }

    public function extractMenuRoute(ServerRequestInterface $request): ?CmsMenuRouteNode
    {
        $attr = $request->getAttribute(MenuRouteContextResolver::REQUEST_ATTRIBUTE);

        return $attr instanceof CmsMenuRouteNode ? $attr : null;
    }

    /**
     * @param array<string, mixed> $viewData
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function prepareTemplateAndContext(
        string $defaultTemplate, array $viewData, string $viewType,
        ?CmsMenuRouteNode $menuRoute, ?PermissionContext $context,
    ): array {
        $menuDefaults = MenuRouteContextResolver::buildTemplateContext($menuRoute, $context);
        $canonicalType = $this->mapCanonicalViewType($viewType);
        $resolvedTpl = $this->viewTemplateResolver?->resolveViewTemplate($canonicalType, $menuRoute?->templateId());
        $tplVars = is_array($resolvedTpl)
            ? [
                'view_template' => $resolvedTpl,
                'layout_mode'   => $resolvedTpl['layout_mode'] ?? 'full_width',
                'style_config'  => $resolvedTpl['style_config'] ?? [],
            ]
            : [];

        $merged = array_merge($menuDefaults, $tplVars, $viewData);
        $isDialogTemplate = str_contains($defaultTemplate, 'modal_') || str_contains($defaultTemplate, 'popup_');
        $customTwig = is_array($resolvedTpl) && ($resolvedTpl['template_id'] ?? null) !== null
            ? ($resolvedTpl['twig_template'] ?? null)
            : null;
        $isGenericEditOnCreate = $viewType === 'create' && $customTwig === 'engine/edit.twig';
        $allowCustomOverride = !$isDialogTemplate
            && !$isGenericEditOnCreate
            && is_string($customTwig)
            && $customTwig !== ''
            && str_starts_with($defaultTemplate, 'engine/');
        $effectiveTemplate = $allowCustomOverride ? $customTwig : $defaultTemplate;

        return [$effectiveTemplate, $merged];
    }

    private function mapCanonicalViewType(string $viewType): string
    {
        return match ($viewType) {
            'create', 'edit', 'form' => 'form',
            'detail', 'peek'         => 'detail',
            'tree', 'workspace'      => 'tree',
            'dashboard'              => 'dashboard',
            default                  => 'list',
        };
    }

    private function resolveRequestedSurface(ServerRequestInterface $request): string
    {
        $header = strtolower(trim($request->getHeaderLine(self::HEADER_SURFACE_REQUEST)));

        return in_array($header, ['workspace', 'drawer'], true) ? $header : '';
    }

    private function isLegacyHtmxDetailPartial(ServerRequestInterface $request, string $viewType): bool
    {
        return $viewType === 'detail'
            && $request->getHeaderLine('HX-Request') === 'true'
            && $request->getHeaderLine('HX-Boosted') !== 'true';
    }

    /**
     * @param array<string, mixed> $mergedData
     */
    private function renderWorkspaceSurface(
        string $template, array $mergedData, ?CmsMenuRouteNode $menuRoute, string $contentType,
    ): ResponseInterface {
        $wrapper = $this->twig->load($template);
        if (!$wrapper->hasBlock('content', $mergedData)) {
            return $this->htmlResponse($this->twig->render($template, $mergedData), $contentType);
        }

        $breadcrumbs = $wrapper->hasBlock('workspace_breadcrumbs', $mergedData)
            ? $wrapper->renderBlock('workspace_breadcrumbs', $mergedData)
            : '';
        $content = $wrapper->renderBlock('content', $mergedData);
        [$assets, $inlineScripts] = $this->extractBlockAssets($wrapper, $mergedData);
        $title = $this->resolveSurfaceTitle($wrapper, $mergedData);
        $menuId = (int) ($mergedData['menu_item_id'] ?? ($menuRoute?->menuItemId() ?? 0));

        return $this->buildSurfaceResponse(
            $breadcrumbs . $content . $inlineScripts,
            'workspace',
            $assets,
            $title,
            $menuId,
            $contentType
        );
    }

    /**
     * @param array<string, mixed> $mergedData
     */
    private function renderDrawerSurface(string $template, array $mergedData, string $contentType): ResponseInterface
    {
        $wrapper = $this->twig->load($template);
        $headerHtml = $this->twig->render('engine/partials/record_drawer_header.twig', $mergedData);
        $innerHtml = $wrapper->hasBlock('content', $mergedData)
            ? $wrapper->renderBlock('content', $mergedData)
            : $this->twig->render($template, $mergedData);
        [$assets, $inlineScripts] = $this->extractBlockAssets($wrapper, $mergedData);
        $title = $this->resolveSurfaceTitle($wrapper, $mergedData);
        $body = '<div class="amm-drawer-surface d-flex flex-column h-100">'
            . $headerHtml
            . '<div class="offcanvas-body p-3 overflow-y-auto flex-grow-1" data-amm-drawer-body="1">'
            . $innerHtml
            . $inlineScripts
            . '</div></div>';

        return $this->buildSurfaceResponse($body, 'drawer', $assets, $title, 0, $contentType);
    }

    /**
     * @param array<string, mixed> $mergedData
     * @return array{0: array{css: list<string>, js: list<string>}, 1: string}
     */
    private function extractBlockAssets(TemplateWrapper $wrapper, array $mergedData): array
    {
        $stylesHtml = $wrapper->hasBlock('styles', $mergedData) ? $wrapper->renderBlock('styles', $mergedData) : '';
        $scriptsHtml = $wrapper->hasBlock('scripts', $mergedData) ? $wrapper->renderBlock('scripts', $mergedData) : '';

        $css = [];
        if ($stylesHtml !== '' && preg_match_all('/<link\b[^>]*\bhref=["\']([^"\']+)["\'][^>]*>/i', $stylesHtml, $cm)) {
            $css = array_values(array_unique(array_filter(array_map('trim', $cm[1]))));
        }

        $js = [];
        $scriptSrcRe = '/<script\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*>\s*<\/script>/i';
        if ($scriptsHtml !== '' && preg_match_all($scriptSrcRe, $scriptsHtml, $jm)) {
            $js = array_values(array_unique(array_filter(array_map('trim', $jm[1]))));
        }
        if ($this->twig->hasExtension(TwigAssetExtension::class)) {
            $ext = $this->twig->getExtension(TwigAssetExtension::class);
            foreach ($ext->getCollector()->drainUnemittedStyles() as $sPath) { $css[] = $ext->asset($sPath); }
            foreach ($ext->getCollector()->drainUnemittedScripts() as $jPath) { $js[] = $ext->asset($jPath); }
            [$css, $js] = [array_values(array_unique($css)), array_values(array_unique($js))];
        }
        $inlineScripts = $scriptsHtml !== '' ? trim((string) preg_replace($scriptSrcRe, '', $scriptsHtml)) : '';

        return [['css' => $css, 'js' => $js], $inlineScripts !== '' ? "\n" . $inlineScripts : ''];
    }

    /** @param array<string, mixed> $mergedData */
    private function enqueueActiveModuleAssets(array $mergedData, ?PermissionContext $context): void
    {
        $modObj = $mergedData['module'] ?? null;
        $modName = $modObj instanceof ModuleMetadata
            ? $modObj->name
            : (string) ($mergedData['current_module'] ?? '');
        if (trim($modName) === '') {
            return;
        }
        unset($context);
        $profile = (string) ($mergedData['active_tier'] ?? ($mergedData['current_level'] ?? 'workspace'));
        $assets = ModuleManifestAssetLookup::findForModule(TierRegistry::getRootDir(), $profile, $modName);
        if ($assets !== [] && $this->twig->hasExtension(TwigAssetExtension::class)) {
            $collector = $this->twig->getExtension(TwigAssetExtension::class)->getCollector();
            $collector->enqueueModuleAssets($modName, $assets);
        }
    }

    /**
     * @param array<string, mixed> $mergedData
     */
    private function resolveSurfaceTitle(TemplateWrapper $wrapper, array $mergedData): string
    {
        $candidates = [
            $mergedData['record_title'] ?? null,
            $mergedData['page_title'] ?? null,
            $mergedData['page_heading'] ?? null,
            ($mergedData['module'] ?? null) instanceof ModuleMetadata ? $mergedData['module']->label : null,
        ];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return preg_replace('/[\r\n]+/', ' ', trim($candidate)) ?? '';
            }
        }
        if ($wrapper->hasBlock('title', $mergedData)) {
            $rendered = trim(strip_tags($wrapper->renderBlock('title', $mergedData)));
            if ($rendered !== '') {
                return preg_replace('/[\r\n]+/', ' ', $rendered) ?? '';
            }
        }

        return '';
    }

    /**
     * @param array{css: list<string>, js: list<string>} $assets
     */
    private function buildSurfaceResponse(
        string $html, string $surface, array $assets, string $title,
        int $menuId, string $contentType = self::HTML_CONTENT_TYPE,
    ): ResponseInterface {
        $assetsJson = SafeHttpHeaderBuilder::stripControlBytes((string) json_encode($assets, JSON_UNESCAPED_SLASHES));
        $response = $this->htmlResponse($html, $contentType);
        $response = SafeHttpHeaderBuilder::withSafeHeader($response, self::HEADER_SURFACE_RENDERED, $surface);
        $response = SafeHttpHeaderBuilder::withSafeHeader($response, self::HEADER_ASSETS, $assetsJson);
        if ($title !== '') {
            $response = SafeHttpHeaderBuilder::withSafeHeader($response, self::HEADER_TITLE, rawurlencode($title));
        }
        if ($menuId > 0) {
            $response = SafeHttpHeaderBuilder::withSafeHeader($response, self::HEADER_MENU_ID, (string) $menuId);
        }

        return $response;
    }

    private function htmlResponse(string $html, string $contentType = self::HTML_CONTENT_TYPE): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Vary', self::VARY_SURFACE);
        $response->getBody()->write($html);

        return $response;
    }
}
