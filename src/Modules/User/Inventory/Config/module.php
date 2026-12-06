<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Inventory\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'inventory',
    'label' => 'Inventory Settings',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('inventory_field_records'),
    'table_alias' => 'inv',
    'route_url' => '/settings/modules/inventory/inventory-fields',
    'api_endpoint' => '/api/v1/inventory/items',
    'icon_class' => 'bi bi-boxes',
    'description' => 'Inventory line items, dynamic columns and pricing configuration',
    'tier' => 'crm',
    'allowed_profiles' => [
        'crm',
    ],
    'default_view' => 'list',
    'has_list' => 1,
    'has_grid' => 0,
    'assets' => ['disable_engine_create' => true],
    'menu' => null,
    'dependencies' => [
        'products',
        'services',
    ],
    'permissions' => [
        'access' => 'Access inventory settings module',
        'edit' => 'Configure inventory columns and tax calculation',
    ],
    'settings' => [],
    'cron' => [],
];
