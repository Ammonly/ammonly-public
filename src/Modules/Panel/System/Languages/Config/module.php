<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$translateIcon = 'bi bi-translate';

return [
    'id' => 17,
    'name' => 'system_languages',
    'is_configuration' => true,
    'label' => 'Languages',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('language_records'),
    'table_alias' => 'lang',
    'primary_key' => 'id',
    'route_url' => '/system/languages',
    'api_endpoint' => '/api/v1/engine/system_languages/list',
    'icon_class' => $translateIcon,
    'description' => 'System languages registry, active locales, and translations catalog',
    'tier' => 'panel',
    'pack' => 'System',
    'is_panel_managed' => true,
    'default_view' => 'tree',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'settings',
        'parent_label' => 'Settings',
        'parent_icon' => 'bi bi-sliders',
        'label' => 'Languages',
        'icon' => $translateIcon,
        'route' => '/system/languages',
        'sort_order' => 20,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_languages module',
        'create' => 'Create system_languages record',
        'edit' => 'Edit system_languages record',
        'delete' => 'Delete system_languages record',
    ],
    'settings' => [],
    'cron' => [],
];
