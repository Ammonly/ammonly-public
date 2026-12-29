<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'orders',
    'label' => 'Orders',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('orders'),
    'table_alias' => 'ord',
    'route_url' => '/orders',
    'api_endpoint' => '/api/v1/engine/orders/list',
    'icon_class' => 'bi bi-bag-check',
    'description' => 'Customer orders and order fulfillment pipeline',
    'tier' => 'workspace',
    'pack' => 'Sales',
    'allowed_profiles' => ['workspace'],
    'menu' => [
        'parent' => 'sales',
        'parent_label' => 'Sales',
        'parent_icon' => 'bi bi-cart3',
        'label' => 'Orders',
        'icon' => 'bi bi-bag-check',
        'sort_order' => 25,
    ],
    'dependencies' => ['opportunities', 'quotes'],
    'permissions' => [
        'access' => 'Access orders module',
        'create' => 'Create orders record',
        'edit' => 'Edit orders record',
        'delete' => 'Delete orders record',
    ],
    'settings' => [],
    'cron' => [],
];
