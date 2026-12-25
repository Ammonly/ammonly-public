<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\LayoutWidgets\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Registers 8/12 Visual CMS & Plugin Studio tabs for Plugins (`layout_widgets`),
 * Pages (`shop_pages`), and Categories (`categories`, `shop_categories`).
 *
 * @package App\Modules\Admin\LayoutWidgets\Domain\Extension
 */
final readonly class CmsStudioExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    private const array SUPPORTED = [
        'layout_widgets',
        'system_menu',
        'shop_pages',
        'categories',
        'shop_categories',
    ];

    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return in_array(strtolower($moduleName), self::SUPPORTED, true);
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        unset($moduleType);

        return match (strtolower($moduleName)) {
            'layout_widgets' => [
                [
                    'id'        => 'plugin_visual_studio',
                    'label'     => 'Plugin Studio',
                    'category'  => 'app',
                    'icon'      => 'bi bi-magic',
                    'partial'   => 'engine/partials/cms_plugin_studio_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit', 'create'],
                ],
                [
                    'id'        => 'plugin_menu_assignment',
                    'label'     => 'Menu Assignment',
                    'category'  => 'app',
                    'icon'      => 'bi bi-diagram-3',
                    'partial'   => 'engine/partials/cms_plugin_menu_assignment_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit', 'create'],
                ],
                [
                    'id'        => 'cms_versions',
                    'label'     => 'Versions',
                    'category'  => 'app',
                    'icon'      => 'bi bi-clock-history',
                    'partial'   => 'engine/partials/cms_versions_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail'],
                ],
            ],
            'system_menu' => [
                [
                    'id'        => 'menu_module_assignment',
                    'label'     => 'Assigned Plugins',
                    'category'  => 'app',
                    'icon'      => 'bi bi-plug',
                    'partial'   => 'engine/partials/cms_menu_plugins_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit'],
                ],
            ],
            'shop_pages' => [
                [
                    'id'        => 'page_visual_studio',
                    'label'     => 'Page Editor',
                    'category'  => 'app',
                    'icon'      => 'bi bi-file-earmark-richtext',
                    'partial'   => 'engine/partials/cms_page_studio_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit', 'create'],
                ],
                [
                    'id'        => 'cms_form_studio',
                    'label'     => 'Form Studio',
                    'category'  => 'app',
                    'icon'      => 'bi bi-ui-checks-grid',
                    'partial'   => 'engine/partials/cms_form_studio_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit', 'create'],
                ],
                [
                    'id'        => 'cms_seo_studio',
                    'label'     => 'SEO & SERP',
                    'category'  => 'app',
                    'icon'      => 'bi bi-search',
                    'partial'   => 'engine/partials/cms_seo_studio_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit'],
                ],
                [
                    'id'        => 'cms_versions',
                    'label'     => 'Versions',
                    'category'  => 'app',
                    'icon'      => 'bi bi-clock-history',
                    'partial'   => 'engine/partials/cms_versions_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail'],
                ],
            ],
            'categories', 'shop_categories' => [
                [
                    'id'        => 'category_visual_studio',
                    'label'     => 'Category Studio',
                    'category'  => 'app',
                    'icon'      => 'bi bi-layout-text-window',
                    'partial'   => 'engine/partials/cms_category_studio_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit', 'create'],
                ],
                [
                    'id'        => 'cms_seo_studio',
                    'label'     => 'SEO & SERP',
                    'category'  => 'app',
                    'icon'      => 'bi bi-search',
                    'partial'   => 'engine/partials/cms_seo_studio_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit'],
                ],
            ],
            default => [],
        };
    }
}
