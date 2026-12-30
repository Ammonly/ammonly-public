<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'cms_pages',
    'label' => 'Pages',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('pages'),
    'table_alias' => 'spg',
    'route_url' => '/cms-pages',
    'api_endpoint' => '/api/v1/engine/cms_pages/list',
    'icon_class' => 'bi bi-file-earmark-richtext',
    'description' => 'Manage static pages, terms of service, and store policies',
    'id' => 128,
    'tier' => 'cms',
    'pack' => 'Start',
    'allowed_profiles' => ['panel', 'cms'],
    'assets' => [
        'include_on_control_plane' => true,
        'shell_scripts'            => [
            '/assets/engine/record/cms-form-helper.js',
            '/assets/js/cms-content-enhancer.js',
            '/assets/js/cms-toc-navigator.js',
        ],
    ],
    'menu' => [
        'parent' => 'navigation',
        'parent_label' => 'Navigation & Appearance',
        'parent_icon' => 'bi bi-layout-sidebar-inset',
        'label' => 'Pages',
        'icon' => 'bi bi-file-earmark-richtext',
        'route' => '/cms-pages',
        'sort_order' => 40,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access CMS pages',
        'create' => 'Create CMS page',
        'edit' => 'Edit CMS page',
        'delete' => 'Delete CMS page',
    ],
    'settings' => [],
    'cron' => [],
];
