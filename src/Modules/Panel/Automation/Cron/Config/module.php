<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'automation_cron',
    'is_configuration' => true,
    'label' => 'CRON',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('cron'),
    'table_alias' => 'c',
    'route_url' => '/automation/cron',
    'api_endpoint' => '/api/v1/engine/automation_cron/list',
    'icon_class' => 'bi bi-clock-history',
    'description' => 'Scheduled cron task manager',
    'id' => 7,
    'tier' => 'panel',
    'pack' => 'Automation',
    'is_panel_managed' => true,
    'default_view' => 'tree',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'automation',
        'parent_label' => 'Automation',
        'parent_icon' => 'bi bi-robot',
        'sort_order' => 10,
        'label' => 'CRON',
        'icon' => 'bi bi-clock-history',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access cron automation module',
        'create' => 'Create cron task',
        'edit' => 'Edit cron task',
        'delete' => 'Delete cron task',
    ],
    'settings' => [],
    'cron' => [],
];
