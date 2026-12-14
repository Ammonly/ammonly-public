<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_menu',
    'is_configuration' => true,
    'label' => 'Menu',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->menuTable(),
    'table_alias' => 'mn',
    'route_url' => '/system/menu',
    'api_endpoint' => '/api/v1/engine/system_menu/list',
    'icon_class' => 'bi bi-list-nested',
    'tier' => 'panel',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'default_view' => 'tree',
    'allowed_profiles' => ['panel'],
    'profiles' => array (
      0 => 'panel',
      1 => 'helpdesk',
      2 => 'crm',
    ),
    'menu' => [
        'parent' => 'navigation',
        'parent_label' => 'Navigation & Appearance',
        'parent_icon' => 'bi bi-layout-sidebar-inset',
        'sort_order' => 5,
        'label' => 'Menu',
        'icon' => 'bi bi-menu-button-wide',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access system navigation menu',
      'create' => 'Create menu item',
      'edit' => 'Edit menu item',
      'delete' => 'Delete menu item',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
