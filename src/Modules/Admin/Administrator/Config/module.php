<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-shield-lock';

return [
    'id' => 97,
    'name' => 'users',
    'is_configuration' => true,
    'label' => 'Users',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->usersTable(),
    'table_alias' => 'admu',
    'route_url' => '/users',
    'api_endpoint' => '/api/v1/engine/users/list',
    'icon_class' => $icon,
    'description' => 'System administrators management module',
    'tier' => 'panel',
    'is_panel_managed' => true,
    'tier_modules' => [
        'panel' => 'panel.users',
        'helpdesk' => 'helpdesk.users',
        'crm' => 'crm.users',
        'shop' => 'shop.users',
    ],
    'allowed_profiles' => array (
      0 => 'panel',
    ),
    'default_view' => 'list',
    'has_list' => 1,
    'has_cards' => 1,
    'has_grid' => 1,
    'menu' => [
        'parent' => 'group_permissions',
        'parent_label' => 'Permissions',
        'parent_icon' => $icon,
        'sort_order' => 20,
        'label' => 'Users',
        'icon' => 'bi bi-people',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access system administrators module',
      'create' => 'Create new administrator',
      'edit' => 'Edit administrator',
      'delete' => 'Delete administrator',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
