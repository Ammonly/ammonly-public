<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_relations_mm',
    'is_configuration' => true,
    'label' => 'Relations M:M',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('relation_mm_records'),
    'table_alias' => 'relmm',
    'route_url' => '/system/relations-mm',
    'api_endpoint' => '/api/v1/engine/system_relations_mm/list',
    'icon_class' => 'bi bi-arrow-left-right',
    'description' => 'M:M relations and multi-module catalog',
    'id' => 27,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Relations M:M',
        'icon' => 'bi bi-arrow-left-right',
        'sort_order' => 60,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_relations_mm module',
        'create' => 'Create system_relations_mm record',
        'edit' => 'Edit system_relations_mm record',
        'delete' => 'Delete system_relations_mm record',
    ],
    'settings' => [],
    'cron' => [],
];
