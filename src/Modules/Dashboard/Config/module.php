<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'dashboard',
    'label' => 'Dashboard',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'route_url' => '/dashboard',
    'api_endpoint' => '/htmx/engine/dashboard/list',
    'icon_class' => 'bi bi-speedometer2',
    'description' => 'Main system analytics dashboard with configurable Gridstack widgets',
    'tier' => 'panel',
    'allowed_profiles' => array (
      0 => 'crm',
      1 => 'helpdesk',
      2 => 'panel',
      3 => 'shop',
    ),
    'default_view' => 'grid',
    'has_list' => 0,
    'has_grid' => 1,
    'menu' => [
        'parent' => null,
        'parent_label' => null,
        'parent_icon' => null,
        'label' => 'Dashboard',
        'icon' => 'bi bi-speedometer2',
        'sort_order' => 1,
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access system dashboard',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
