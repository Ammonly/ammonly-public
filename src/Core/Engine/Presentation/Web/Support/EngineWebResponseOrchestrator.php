<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\MenuRouteContextResolver;
use App\Core\Cms\Domain\Model\CmsMenuRouteNode;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Twig\TemplateWrapper;

/**
 * Central HTML & Surface Response Orchestrator for all Engine and Module Workspaces.
 *
 * Unifies:
 * 1. `MenuRouteContext` enrichment (`menu_item_id`, `menu_lineage_ids`, `page_heading`, SEO metadata).
 * 2. `#1080` `ViewTemplateResolverService` resolution (`list`, `tree`, `detail`, `form`, `dashboard`).
 * 3. `X-Ammonly-Surface: workspace | drawer` partial swaps with `X-Ammonly-Assets` head asset diffing.
 */
final readonly class EngineWebResponseOrchestrator
{
    public const string HEADER_SURFACE_REQUEST = 'X-Ammonly-Surface';
    public const string HEADER_SURFACE_RENDERED = 'X-Ammonly-Surface-Rendered';
    public const string HEADER_ASSETS = 'X-Ammonly-Assets';
    public const string HEADER_TITLE = 'X-Ammonly-Title';
    public const string HEADER_MENU_ID = 'X-Ammonly-Menu-Id';
    private const string HTML_CONTENT_TYPE = 'text/html; charset=UTF-8';
    private const string VARY_SURFACE = 'X-Ammonly-Surface, HX-Request';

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
        ServerRequestInterface $request,
        string $defaultTemplate,
        array $viewData,
        string $viewType = 'list',
        ?PermissionContext $context = null,
        string $contentType = self::HTML_CONTENT_TYPE,
    ): ResponseInterface {
        $menuRoute = $this->extractMenuRoute($request);
        [$template, $mergedData] = $this->prepareTemplateAndContext(
            $defaultTemplate,
            $viewData,
            $viewType,
            $menuRoute,
            $context
        );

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
        string $defaultTemplate,
        array $viewData,
        string $viewType,
        ?CmsMenuRouteNode $menuRoute,
        ?PermissionContext $context,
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
        string $template,
        array $mergedData,
        ?CmsMenuRouteNode $menuRoute,
        string $contentType,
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
    private function renderDrawerSurface(
        string $template,
        array $mergedData,
        string $contentType,
    ): ResponseInterface {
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
        $inlineScripts = $scriptsHtml !== '' ? trim((string) preg_replace($scriptSrcRe, '', $scriptsHtml)) : '';

        return [['css' => $css, 'js' => $js], $inlineScripts !== '' ? "\n" . $inlineScripts : ''];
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
        string $html,
        string $surface,
        array $assets,
        string $title,
        int $menuId,
        string $contentType = self::HTML_CONTENT_TYPE,
    ): ResponseInterface {
        $response = $this->htmlResponse($html, $contentType)
            ->withHeader(self::HEADER_SURFACE_RENDERED, $surface)
            ->withHeader(self::HEADER_ASSETS, (string) json_encode($assets, JSON_UNESCAPED_SLASHES));
        if ($title !== '') {
            $response = $response->withHeader(self::HEADER_TITLE, rawurlencode($title));
        }
        if ($menuId > 0) {
            $response = $response->withHeader(self::HEADER_MENU_ID, (string) $menuId);
        }

        return $response;
    }

    private function htmlResponse(string $html, string $contentType = self::HTML_CONTENT_TYPE): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', $contentType)
            ->withHeader('Vary', self::VARY_SURFACE);
        $response->getBody()->write($html);

        return $response;
    }
}
