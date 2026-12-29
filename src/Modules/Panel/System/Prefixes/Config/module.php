<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_prefixes',
    'is_configuration' => true,
    'label' => 'Prefixes',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('prefix_records'),
    'table_alias' => 'prf',
    'route_url' => '/system/prefixes',
    'api_endpoint' => '/api/v1/engine/system_prefixes/list',
    'icon_class' => 'bi bi-123',
    'description' => 'System record number prefix sequence generator catalog',
    'id' => 34,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Prefixes',
        'icon' => 'bi bi-123',
        'sort_order' => 80,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_prefixes module',
        'create' => 'Create system_prefixes record',
        'edit' => 'Edit system_prefixes record',
        'delete' => 'Delete system_prefixes record',
    ],
    'settings' => [],
    'cron' => [],
];
