<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-truck';

return [
    'id' => 96,
    'name' => 'suppliers',
    'label' => 'Suppliers',
    'type' => 'crud',
    'version' => '1.0.0',
    'route_url' => '/suppliers',
    'api_endpoint' => '/api/v1/engine/suppliers/list',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('suppliers'),
    'table_alias' => 'sup',
    'icon_class' => $icon,
    'description' => 'Supplier catalog, brand and vendor management module',
    'tier' => 'workspace',
    'pack' => 'Directory',
    'allowed_profiles' => ['workspace'],
    'default_view' => 'list',
    'has_list' => 1,
    'has_grid' => 1,
    'prefix' => [
        'code' => 'SUP',
        'field_key' => 'name',
    ],
    'menu' => [
        'parent' => 'crm',
        'parent_label' => 'CRM',
        'parent_icon' => 'bi bi-people',
        'sort_order' => 25,
        'icon' => $icon,
        'label' => 'Suppliers',
    ],
];
