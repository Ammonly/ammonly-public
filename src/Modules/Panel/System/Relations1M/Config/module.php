<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_relations_1m',
    'is_configuration' => true,
    'label' => 'Relations 1:M',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('relation_1m_records'),
    'table_alias' => 'rel',
    'route_url' => '/system/relations-1m',
    'api_endpoint' => '/api/v1/engine/system_relations_1m/list',
    'icon_class' => 'bi bi-arrow-down-right-square',
    'description' => '1:M relations and related view tabs catalog',
    'id' => 24,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Relations 1:M',
        'icon' => 'bi bi-arrow-down-right-square',
        'sort_order' => 55,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_relations_1m module',
        'create' => 'Create system_relations_1m record',
        'edit' => 'Edit system_relations_1m record',
        'delete' => 'Delete system_relations_1m record',
    ],
    'settings' => [],
    'cron' => [],
];
