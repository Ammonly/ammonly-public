<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'discounts',
    'is_configuration' => true,
    'label' => 'Discounts & Offers',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('discounts'),
    'table_alias' => 'disc',
    'route_url' => '/settings/discounts',
    'api_endpoint' => '/htmx/discount/list',
    'icon_class' => 'bi bi-percent',
    'description' => 'Discount rates and global percentage/amount deductions',
    'tier' => 'panel',
    'allowed_profiles' => [
        'panel',
        'helpdesk',
        'crm',
    ],
    'menu' => [
        'parent' => 'settings',
        'parent_label' => 'Settings',
        'parent_icon' => 'bi bi-sliders',
        'sort_order' => 40,
        'label' => 'Discounts & Offers',
        'icon' => 'bi bi-percent',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access discounts module',
      'create' => 'Create discount',
      'edit' => 'Edit discount',
      'delete' => 'Delete discount',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
