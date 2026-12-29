<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Application\Service\CategoryTreeMenuBuilder;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Start\Settings\Infrastructure\Adapter\CmsCatalogAdapter;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use Twig\Environment as TwigEnvironment;

/**
 * Multi-level Categories & Knowledge Base Tree Menu Plugin Block.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class CategoriesTreeWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'tiles', 'compact', 'kb_sidebar', 'docs_sidebar'];

    private CategoryTreeMenuBuilder $treeBuilder;

    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        private CmsViewAccessPolicy $viewAccessPolicy = new CmsViewAccessPolicy(),
        private ?TwigEnvironment $twig = null,
        private ?CmsPageService $pageService = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null
    ) {
        $provider = $this->catalogService !== null
            ? new CmsCatalogAdapter($this->catalogService, $this->pageService, $this->viewAccessPolicy)
            : null;
        $this->treeBuilder = new CategoryTreeMenuBuilder($provider, $this->hierarchyRouter);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $title = trim((string) ($options['title'] ?? 'Categories'));
        $variant = $this->resolveVariant($options);
        if (in_array($variant, ['kb_sidebar', 'docs_sidebar'], true)) {
            $options['mode'] ??= 'knowledge_base';
            $options['show_articles_in_tree'] ??= true;
        }
        $mode = (string) ($options['mode'] ?? 'shop');
        $base = CmsBlockSupport::shopBase($options);
        $options['base_prefix'] ??= $base;
        $isCms = in_array(strtolower(trim($mode)), ['blog', 'knowledge_base', 'kb', 'cms'], true);
        $basePrefix = $isCms ? $base . '/blog/' : $base . '/category/';

        $tree = $this->treeBuilder->buildTree($options);
        if ($tree === []) {
            return '';
        }

        $wrapped = CmsBlockSupport::isWrappedByChrome($options);
        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/categories_tree.twig', [
            'title'             => $title,
            'variant'           => $variant,
            'base_prefix'       => $basePrefix,
            'categories'        => $tree,
            'wrapped_by_chrome' => $wrapped,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($tree, $title, $variant, $wrapped);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /** @param list<array<string, mixed>> $tree */
    private function renderFallback(array $tree, string $title, string $variant, bool $wrapped): string
    {
        $e = CmsBlockSupport::esc(...);
        if ($variant === 'tiles') {
            $cards = '';
            foreach ($tree as $cat) {
                $href = (string) ($cat['url'] ?? '');
                $badge = !empty($cat['show_count'])
                    ? '<span class="shop-badge shop-badge--neutral tabular-nums">' . (int) $cat['count'] . '</span>'
                    : '';
                $cards .= '<a href="' . $e($href) . '" class="shop-card shop-cat-tile">'
                    . '<div class="shop-cat-tile__media"><img src="' . $e((string) $cat['image_url'])
                    . '" alt="' . $e((string) $cat['name']) . '" width="320" height="200" loading="lazy" '
                    . 'class="shop-cat-tile__img"></div><div class="shop-cat-tile__body">'
                    . '<strong class="shop-cat-tile__name">' . $e((string) $cat['name']) . '</strong>'
                    . $badge . '</div></a>';
            }
            $head = (!$wrapped && $title !== '') ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '';

            return '<section class="shop-cat-tiles">' . $head
                . '<div class="shop-cat-tiles__grid">' . $cards . '</div></section>';
        }

        $list = '<ul class="shop-cat-tree shop-cat-tree--' . $e($variant) . '">'
            . $this->renderFallbackNodes($tree) . '</ul>';
        if ($wrapped) {
            return $list;
        }

        return '<section class="shop-card shop-cat-tree-card">'
            . ($title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '')
            . $list . '</section>';
    }

    /** @param list<array<string, mixed>> $nodes */
    private function renderFallbackNodes(array $nodes): string
    {
        $items = '';
        foreach ($nodes as $cat) {
            $link = $this->renderCategoryLink($cat);
            $subCats = is_array($cat['children'] ?? null) ? $cat['children'] : [];
            $articles = is_array($cat['articles'] ?? null) ? $cat['articles'] : [];
            $nestedHtml = $this->renderFallbackNodes($subCats) . $this->renderFallbackArticles($articles);
            $items .= $nestedHtml !== ''
                ? $this->wrapBranchNode($link, $nestedHtml, !empty($cat['is_open']))
                : '<li class="shop-cat-tree__item">' . $link . '</li>';
        }

        return $items;
    }

    /** @param array<string, mixed> $cat */
    private function renderCategoryLink(array $cat): string
    {
        $e = CmsBlockSupport::esc(...);
        $isAct = !empty($cat['is_active']);
        $cls = 'shop-cat-tree__link' . ($isAct ? ' is-active fw-semibold' : '');
        $aria = $isAct ? ' aria-current="page"' : '';
        $iconCls = trim((string) ($cat['icon_class'] ?? ''));
        $iconHtml = $iconCls !== '' ? sprintf('<i class="%s me-1.5" aria-hidden="true"></i>', $e($iconCls)) : '';
        $cnt = !empty($cat['show_count'])
            ? sprintf('<span class="shop-badge shop-badge--neutral tabular-nums">%d</span>', (int) $cat['count'])
            : '';

        return sprintf(
            '<a href="%s" class="%s"%s><span>%s%s</span>%s</a>',
            $e((string) ($cat['url'] ?? '')),
            $cls,
            $aria,
            $iconHtml,
            $e((string) ($cat['name'] ?? '')),
            $cnt
        );
    }

    private function wrapBranchNode(string $link, string $nestedHtml, bool $isOpen): string
    {
        $openAttr = $isOpen ? ' open' : '';

        return '<li class="shop-cat-tree__item"><details class="shop-cat-tree__details"' . $openAttr . '>'
            . '<summary class="shop-cat-tree__summary">' . $link . '</summary>'
            . '<ul class="shop-cat-tree__children">' . $nestedHtml . '</ul></details></li>';
    }

    /** @param list<array<string, mixed>> $articles */
    private function renderFallbackArticles(array $articles): string
    {
        $e = CmsBlockSupport::esc(...);
        $html = '';
        foreach ($articles as $art) {
            $isAct = !empty($art['is_active']);
            $cls = 'shop-cat-tree__link shop-cat-tree__link--article' . ($isAct ? ' is-active fw-semibold' : '');
            $aria = $isAct ? ' aria-current="page"' : '';
            $html .= sprintf(
                '<li class="shop-cat-tree__article-item"><a href="%s" class="%s"%s><span>%s</span></a></li>',
                $e((string) ($art['url'] ?? '')),
                $cls,
                $aria,
                $e((string) ($art['title'] ?? ''))
            );
        }

        return $html;
    }
}
