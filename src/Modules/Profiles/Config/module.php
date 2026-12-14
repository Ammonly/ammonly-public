<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_profiles',
    'is_configuration' => true,
    'label' => 'Profiles',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('profiles'),
    'table_alias' => 'prof',
    'route_url' => '/system/profiles',
    'api_endpoint' => '/api/v1/engine/system_profiles/list',
    'icon_class' => 'bi bi-person-badge',
    'description' => 'Permission profiles and module/field access control manager',
    'has_tree' => true,
    'default_view' => 'tree',
    'tier' => 'panel',
    'is_panel_managed' => true,
    'tier_modules' => [
        'panel' => 'system_profiles',
        'helpdesk' => 'system_profiles',
        'crm' => 'system_profiles',
        'shop' => 'system_profiles',
    ],
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'system',
        'parent_label' => 'System',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Profiles',
        'icon' => 'bi bi-person-badge',
        'sort_order' => 15,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_profiles module',
        'create' => 'Create system_profiles record',
        'edit' => 'Edit system_profiles record',
        'delete' => 'Delete system_profiles record',
    ],
    'settings' => [],
    'cron' => [],
];
