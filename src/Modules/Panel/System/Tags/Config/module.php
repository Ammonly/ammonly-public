<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_tags',
    'is_configuration' => true,
    'label' => 'Tags',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('tag_records'),
    'table_alias' => 'tg',
    'route_url' => '/system/tags',
    'api_endpoint' => '/api/v1/engine/system_tags/list',
    'icon_class' => 'bi bi-tags',
    'description' => 'System tags and user-created tags catalog with block and creator governance',
    'id' => 25,
    'tier' => 'panel',
    'pack' => 'System',
    'is_panel_managed' => true,
    'default_view' => 'tree',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Tags',
        'icon' => 'bi bi-tags',
        'sort_order' => 55,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_tags module',
        'create' => 'Create system_tags record',
        'edit' => 'Edit system_tags record',
        'delete' => 'Delete system_tags record',
    ],
    'settings' => [],
    'cron' => [],
];
