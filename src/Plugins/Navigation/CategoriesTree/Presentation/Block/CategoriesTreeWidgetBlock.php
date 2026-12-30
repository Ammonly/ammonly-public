<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Navigation\CategoriesTree\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Application\Service\CategoryHierarchyRouter;
use App\Core\Content\Application\Service\CategoryTreeMenuBuilder;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Content\Pages\Application\Service\CmsPageService;
use App\Core\Content\Settings\Infrastructure\Adapter\CmsCatalogAdapter;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;

/**
 * Multi-level Categories & Knowledge Base Tree Menu Page Plugin.
 */
final readonly class CategoriesTreeWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'tiles', 'compact', 'kb_sidebar', 'docs_sidebar'];

    private CategoryTreeMenuBuilder $treeBuilder;

    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        private TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
        ?TwigEnvironment $twig = null,
        private ?CmsPageService $pageService = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
    ) {
        parent::__construct($twig);
        $provider = $this->catalogService !== null
            ? new CmsCatalogAdapter($this->catalogService, $this->pageService, $this->viewAccessPolicy)
            : null;
        $this->treeBuilder = new CategoryTreeMenuBuilder($provider, $this->hierarchyRouter);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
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

        return $this->renderPluginTemplate(
            'categories_tree',
            [
                'title'             => $title,
                'variant'           => $variant,
                'base_prefix'       => $basePrefix,
                'categories'        => $tree,
                'wrapped_by_chrome' => CmsBlockSupport::isWrappedByChrome($options),
            ],
            'cms/plugins/categories_tree.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
