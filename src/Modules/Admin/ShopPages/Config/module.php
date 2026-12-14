<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'shop_pages',
    'label' => 'Pages',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('pages'),
    'table_alias' => 'spg',
    'route_url' => '/shop-pages',
    'api_endpoint' => '/api/v1/engine/shop_pages/list',
    'icon_class' => 'bi bi-file-earmark-richtext',
    'description' => 'Manage static pages, terms of service, and store policies',
    'id' => 128,
    'tier' => 'panel',
    'allowed_profiles' => ['panel', 'shop'],
    'fields' => [
        'id' => [
            'label' => 'ID',
            'uitype' => 2001,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 10,
        ],
        'title' => [
            'label' => 'Page Title',
            'uitype' => 1001,
            'is_mandatory' => true,
            'placeholder' => 'e.g. Terms of Service',
            'sort_order' => 20,
        ],
        'name' => [
            'label' => 'Page Name',
            'uitype' => 1001,
            'placeholder' => 'e.g. Terms of Service',
            'sort_order' => 25,
        ],
        'slug' => [
            'label' => 'Slug URL',
            'uitype' => 1001,
            'is_mandatory' => true,
            'is_unique' => true,
            'placeholder' => 'e.g. terms-of-service',
            'sort_order' => 30,
        ],
        'content' => [
            'label' => 'Page Content',
            'uitype' => 1019,
            'is_mandatory' => true,
            'is_sortable' => false,
            'is_filterable' => false,
            'placeholder' => 'Article or policy content in HTML',
            'sort_order' => 40,
        ],
        'excerpt' => [
            'label' => 'Short Description / Excerpt',
            'uitype' => 1002,
            'is_sortable' => false,
            'is_filterable' => false,
            'sort_order' => 50,
        ],
        'meta_title' => [
            'label' => 'Meta Title SEO',
            'uitype' => 1001,
            'sort_order' => 60,
        ],
        'meta_description' => [
            'label' => 'Meta Description SEO',
            'uitype' => 1002,
            'is_sortable' => false,
            'is_filterable' => false,
            'sort_order' => 70,
        ],
        'is_active' => [
            'label' => 'Active',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 80,
        ],
        'sort_order' => [
            'label' => 'Sort Order',
            'uitype' => 2001,
            'is_filterable' => false,
            'default_value' => '0',
            'sort_order' => 90,
        ],
    ],
    'menu' => [
        'parent' => 'navigation',
        'parent_label' => 'Navigation & Appearance',
        'parent_icon' => 'bi bi-layout-sidebar-inset',
        'label' => 'Pages',
        'icon' => 'bi bi-file-earmark-richtext',
        'route' => '/shop-pages',
        'sort_order' => 40,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access shop pages',
        'create' => 'Create shop page',
        'edit' => 'Edit shop page',
        'delete' => 'Delete shop page',
    ],
    'settings' => [],
    'cron' => [],
];
