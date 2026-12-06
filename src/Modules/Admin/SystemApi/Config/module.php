<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 295,
    'name' => 'system_api',
    'is_configuration' => true,
    'label' => 'API Accounts',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('api_key_records'),
    'table_alias' => 'apik',
    'route_url' => '/system/api',
    'api_endpoint' => '/api/v1/panel/system/engine/system_api',
    'icon_class' => 'bi bi-key-fill',
    'description' => 'Multi-tier API accounts, identity bindings, and compiled endpoint inspector',
    'has_tree' => true,
    'default_view' => 'tree',
    'tier' => 'panel',
    'is_panel_managed' => true,
    'tier_modules' => [
        'panel' => 'system_api',
        'helpdesk' => 'system_api',
        'crm' => 'system_api',
        'shop' => 'system_api',
    ],
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'permissions',
        'parent_label' => 'Permissions',
        'parent_icon' => 'bi bi-shield-lock',
        'label' => 'API Accounts',
        'icon' => 'bi bi-key-fill',
        'sort_order' => 55,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_api module',
        'create' => 'Create API account record',
        'edit' => 'Edit API account record',
        'delete' => 'Delete API account record',
    ],
    'settings' => [],
    'cron' => [],
];
