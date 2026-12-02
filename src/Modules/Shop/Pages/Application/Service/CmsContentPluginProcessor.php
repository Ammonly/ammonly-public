<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CmsRichMediaParser;
use App\Core\Layout\Application\Service\PositionManager;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Application\Service\StorefrontTokenResolver;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;

/**
 * CMS Content Plugin Shortcode Processor.
 *
 * Parses and renders inline widget and layout position shortcodes inside CMS articles:
 *   - `{{ widget:latest_articles limit=3 title="Recent Guides" }}`
 *   - `{{ widget:featured_products limit=4 }}`
 *   - `{{ widget:categories_tree mode="blog" }}`
 *   - `{{ widget:custom_html title="Notice" html="Promo text" }}`
 *   - `{{ position:sidebar-right }}`
 *
 * Pure Application layer service with zero imports from Presentation.
 *
 * @package App\Modules\Shop\Pages\Application\Service
 */
final class CmsContentPluginProcessor
{
    private const string REGEX_WIDGET_TAG = '/\{\{\s*(?:widget|plugin):(\w+)((?:\s+[^}]*)?)\s*\}\}/i';
    private const string REGEX_POSITION_TAG =
        '/(?:\{\{\s*position:([a-z0-9_-]+)\s*\}\}|\{\s*loadposition\s+([a-z0-9_-]+)\s*\})/i';
    private const string REGEX_LOADMODULE_TAG = '/\{\s*loadmodule\s+([a-z0-9_-]+)\s*\}/i';

    /** @var array<string, BlockInterface> */
    private array $widgetRegistry = [];

    /**
     * @param array<string, BlockInterface> $customWidgets
     */
    public function __construct(
        private readonly ?ShopPageService $pageService = null,
        private readonly ?ShopCatalogService $catalogService = null,
        private readonly ?PositionManager $positionManager = null,
        array $customWidgets = [],
        private readonly ?\Closure $positionRenderer = null,
        private readonly ?StorefrontTokenResolver $tokenResolver = null,
        private readonly StorefrontViewAccessPolicy $viewAccessPolicy = new StorefrontViewAccessPolicy(),
        private readonly ?CmsRichMediaParser $richMediaParser = null,
    ) {
        foreach ($customWidgets as $alias => $block) {
            $this->registerWidget((string) $alias, $block);
        }
    }

    public function richMediaParser(): CmsRichMediaParser
    {
        return $this->richMediaParser ?? new CmsRichMediaParser();
    }

    /**
     * Registers a custom widget block under a shortcode alias.
     */
    public function registerWidget(string $alias, BlockInterface $block): void
    {
        $cleanAlias = strtolower(trim($alias));
        if ($cleanAlias !== '') {
            $this->widgetRegistry[$cleanAlias] = $block;
        }
    }

    /**
     * Processes inline `{{ video:... }}`, `{{ widget:... }}`, and `{{ position:... }}` tags inside HTML content
     * while shielding `<pre>` and `<code>` blocks from shortcode/token expansion.
     *
     * @param array<string, mixed> $contextOptions
     */
    public function process(string $contentHtml, array $contextOptions = []): string
    {
        if (!str_contains($contentHtml, "\x7B")) {
            return $contentHtml;
        }

        $parser = $this->richMediaParser();
        $shielded = $parser->shieldCodeBlocks($contentHtml);
        $processedVideos = $parser->renderVideoShortcodes($shielded['html']);
        $processedWidgets = $this->replaceWidgetTags($processedVideos, $contextOptions);
        $processedPositions = $this->replacePositionTags($processedWidgets, $contextOptions);
        $processedModules = $this->replaceLoadModuleTags($processedPositions, $contextOptions);
        $tokenResolver = ($contextOptions['token_resolver'] ?? null) instanceof StorefrontTokenResolver
            ? $contextOptions['token_resolver']
            : ($this->tokenResolver ?? new StorefrontTokenResolver());

        return $parser->restoreCodeBlocks($tokenResolver->resolve($processedModules), $shielded['placeholders']);
    }

    /** @param array<string, mixed> $contextOptions */
    private function replaceWidgetTags(string $contentHtml, array $contextOptions): string
    {
        return (string) preg_replace_callback(
            self::REGEX_WIDGET_TAG,
            function (array $matches) use ($contextOptions): string {
                $alias = strtolower($matches[1]);
                $merged = array_merge($contextOptions, $this->parseAttributes($matches[2]));
                if (isset($this->widgetRegistry[$alias])) {
                    return $this->widgetRegistry[$alias]->render($merged);
                }

                return $this->renderBuiltInWidget($alias, $merged);
            },
            $contentHtml
        );
    }

    /** @param array<string, mixed> $contextOptions */
    private function replacePositionTags(string $contentHtml, array $contextOptions): string
    {
        return (string) preg_replace_callback(
            self::REGEX_POSITION_TAG,
            function (array $matches) use ($contextOptions): string {
                $positionCode = trim($matches[1] !== '' ? $matches[1] : ($matches[2] ?? ''));
                if ($this->positionRenderer !== null) {
                    return (string) ($this->positionRenderer)($positionCode, $contextOptions);
                }
                if ($this->positionManager === null) {
                    return '';
                }

                return $this->positionManager->renderPosition($positionCode, 'shop', $contextOptions);
            },
            $contentHtml
        );
    }

    /** @param array<string, mixed> $contextOptions */
    private function replaceLoadModuleTags(string $contentHtml, array $contextOptions): string
    {
        return (string) preg_replace_callback(
            self::REGEX_LOADMODULE_TAG,
            function (array $matches) use ($contextOptions): string {
                $alias = strtolower(trim($matches[1]));
                if (isset($this->widgetRegistry[$alias])) {
                    return $this->widgetRegistry[$alias]->render($contextOptions);
                }

                return $this->renderBuiltInWidget($alias, $contextOptions);
            },
            $contentHtml
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderBuiltInWidget(string $alias, array $options): string
    {
        return match ($alias) {
            'latest_articles'   => $this->renderLatestArticles($options),
            'featured_products' => $this->renderFeaturedProducts($options),
            'categories_tree'   => $this->renderCategoriesTree($options),
            'custom_html'       => $this->renderCustomHtml($options),
            default             => '',
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderCategoriesTree(array $options): string
    {
        if ($this->catalogService === null) {
            return '';
        }

        $visitorCtx = $this->resolveVisitorContext($options);
        $categories = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(),
            $this->viewAccessPolicy,
            $visitorCtx
        );
        if ($categories === []) {
            return '';
        }

        $mode = strtolower(trim((string) ($options['mode'] ?? 'catalog')));
        $prefix = $mode === 'blog' ? '/shop/blog/' : '/shop/category/';
        $title = htmlspecialchars((string) ($options['title'] ?? 'Categories'), ENT_QUOTES, 'UTF-8');

        $items = '';
        foreach ($categories as $cat) {
            $slug = htmlspecialchars($cat->slug, ENT_QUOTES, 'UTF-8');
            $name = htmlspecialchars($cat->name, ENT_QUOTES, 'UTF-8');
            $items .= sprintf(
                '<li class="list-group-item bg-transparent px-0 py-1.5">'
                . '<a href="%s%s" class="shop-text-heading text-decoration-none fw-medium">%s</a></li>',
                $prefix,
                $slug,
                $name
            );
        }

        return sprintf(
            '<section class="shop-surface-card p-3 rounded-3 my-3">'
            . '<h3 class="h6 fw-bold shop-text-heading mb-2">%s</h3>'
            . '<ul class="list-group list-group-flush mb-0">%s</ul></section>',
            $title,
            $items
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderLatestArticles(array $options): string
    {
        if ($this->pageService === null) {
            return '';
        }

        $limit = max(1, (int) ($options['limit'] ?? 5));
        $lang = (string) ($options['language_code'] ?? '*');
        $title = htmlspecialchars((string) ($options['title'] ?? 'Latest Articles'), ENT_QUOTES, 'UTF-8');
        $visitorCtx = $this->resolveVisitorContext($options);
        $accessible = $this->pageService->filterAccessiblePages(
            $this->pageService->getNavigationPages($lang),
            $this->viewAccessPolicy,
            $visitorCtx
        );
        if ($this->catalogService !== null) {
            $allCats = $this->catalogService->getAllCategories();
            $accessible = array_values(array_filter(
                $accessible,
                fn($article): bool => $this->catalogService->isCategoryIdAccessible(
                    $article->categoryId,
                    $allCats,
                    $this->viewAccessPolicy,
                    $visitorCtx
                )
            ));
        }
        $articles = array_slice($accessible, 0, $limit);
        if ($articles === []) {
            return '';
        }

        $items = '';
        foreach ($articles as $article) {
            $slug = htmlspecialchars($article->slug, ENT_QUOTES, 'UTF-8');
            $itemTitle = htmlspecialchars($article->title, ENT_QUOTES, 'UTF-8');
            $items .= sprintf(
                '<li class="list-group-item bg-transparent px-0 py-2">'
                . '<a href="/shop/%s" class="shop-text-heading text-decoration-none">%s</a></li>',
                $slug,
                $itemTitle
            );
        }

        return sprintf(
            '<section class="shop-surface-card card border-0 shadow-sm p-3 rounded-3 my-3">'
            . '<h3 class="h6 fw-bold shop-text-heading mb-2">%s</h3>'
            . '<ul class="list-group list-group-flush mb-0">%s</ul></section>',
            $title,
            $items
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderFeaturedProducts(array $options): string
    {
        if ($this->catalogService === null) {
            return '';
        }

        $limit = max(1, (int) ($options['limit'] ?? 4));
        $title = htmlspecialchars((string) ($options['title'] ?? 'Featured Products'), ENT_QUOTES, 'UTF-8');
        $visitorCtx = $this->resolveVisitorContext($options);
        $allCats = $this->catalogService->getAllCategories();
        $rawProducts = $this->catalogService->getFeaturedProducts($limit * 3);
        $products = array_slice(array_values(array_filter(
            $rawProducts,
            fn($product): bool => $this->catalogService->isCategoryIdAccessible(
                $product->categoryId,
                $allCats,
                $this->viewAccessPolicy,
                $visitorCtx
            )
        )), 0, $limit);
        if ($products === []) {
            return '';
        }

        $cards = '';
        foreach ($products as $product) {
            $slug = htmlspecialchars($product->slug, ENT_QUOTES, 'UTF-8');
            $name = htmlspecialchars($product->productName, ENT_QUOTES, 'UTF-8');
            $cards .= sprintf(
                '<div class="col-12 col-sm-6"><a href="/shop/p/%s" class="fw-semibold shop-text-heading">%s</a></div>',
                $slug,
                $name
            );
        }

        return sprintf(
            '<section class="my-3"><h3 class="h6 fw-bold shop-text-heading mb-2">%s</h3>'
            . '<div class="row g-2">%s</div></section>',
            $title,
            $cards
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function resolveVisitorContext(array $options): array
    {
        return is_array($options['visitor_context'] ?? null)
            ? $options['visitor_context']
            : ['is_authenticated' => false, 'user_id' => null];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderCustomHtml(array $options): string
    {
        $rawHtml = (string) ($options['html'] ?? $options['content'] ?? '');
        $title = isset($options['title']) ? trim((string) $options['title']) : '';
        $sanitized = HtmlSanitizerService::sanitizeRichText($rawHtml);
        if ($sanitized === '' && $title === '') {
            return '';
        }

        $header = $title !== ''
            ? '<h3 class="h6 fw-bold shop-text-heading mb-2">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h3>'
            : '';

        return '<div class="shop-custom-widget shop-surface-card card border-0 shadow-sm p-3 rounded-3 my-3">'
            . $header . '<div>' . $sanitized . '</div></div>';
    }

    /**
     * @return array<string, mixed>
     */
    private function parseAttributes(string $rawParams): array
    {
        $attributes = [];
        $decoded = html_entity_decode($rawParams, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim($decoded) === '') {
            return $attributes;
        }

        $pattern = '/([a-z0-9_]+)=(?:"([^"]*)"|\'([^\']*)\'|(\S+))/i';
        if (preg_match_all($pattern, $decoded, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $key = strtolower($match[1]);
                $val = $this->extractMatchedAttrValue($match);
                $attributes[$key] = is_numeric($val) ? (int) $val : $val;
            }
        }

        return $attributes;
    }

    /** @param array<int, string> $match */
    private function extractMatchedAttrValue(array $match): string
    {
        if ($match[2] !== '') {
            return $match[2];
        }

        return $match[3] !== '' ? $match[3] : ($match[4] ?? '');
    }
}
