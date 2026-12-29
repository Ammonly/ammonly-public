<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_sections',
    'is_configuration' => true,
    'label' => 'Sections',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('section_records'),
    'table_alias' => 'sec',
    'route_url' => '/system/sections',
    'api_endpoint' => '/api/v1/engine/system_sections/list',
    'icon_class' => 'bi bi-layout-split',
    'description' => 'Module field sections management',
    'id' => 37,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Sections',
        'icon' => 'bi bi-layout-split',
        'sort_order' => 85,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_sections module',
        'create' => 'Create system_sections record',
        'edit' => 'Edit system_sections record',
        'delete' => 'Delete system_sections record',
    ],
    'settings' => [],
    'cron' => [],
];
