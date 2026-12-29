<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 103,
    'name' => 'carts',
    'label' => 'Carts',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('carts'),
    'table_alias' => 'crt',
    'route_url' => '/carts',
    'api_endpoint' => '/api/v1/engine/carts/list',
    'icon_class' => 'bi bi-cart3',
    'description' => 'Storefront shopping carts with inventory line items and quote/order conversion',
    'tier' => 'workspace',
    'pack' => 'Marketing',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => true,
    'has_kanban' => true,
    'kanban_field_name' => 'cart_status',
    'prefix' => [
        'code' => 'CRT',
        'field_key' => 'cart_number',
        'pattern' => 'CRT/{YYYY}/{NR}',
        'leading_zeros' => 5,
    ],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access carts module',
        'create' => 'Create new cart',
        'edit' => 'Edit existing cart',
        'delete' => 'Delete cart',
    ],
    'settings' => [],
    'cron' => [],
];
