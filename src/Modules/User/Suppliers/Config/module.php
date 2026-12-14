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
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('suppliers'),
    'table_alias' => 'sup',
    'icon_class' => $icon,
    'description' => 'Supplier catalog, brand and vendor management module',
    'tier' => 'crm',
    'allowed_profiles' => ['crm'],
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
    'sections' => [
        [
            'name' => 'basic',
            'label' => 'Basic',
            'icon' => $icon,
            'sort_order' => 10,
            'is_default' => 1,
        ],
        [
            'name' => 'contact_info',
            'label' => 'Contact Information',
            'icon' => 'bi bi-telephone',
            'sort_order' => 20,
            'is_default' => 0,
        ],
        [
            'name' => 'shop_sharing',
            'label' => 'Storefront Sharing',
            'icon' => 'bi bi-shop',
            'sort_order' => 30,
            'is_default' => 0,
        ],
        [
            'name' => 'description',
            'label' => 'Description & Presentation',
            'icon' => 'bi bi-card-text',
            'sort_order' => 40,
            'is_default' => 0,
        ],
    ],
    'fields' => [
        'name' => [
            'type' => 'string',
            'label' => 'Supplier / Brand Name',
            'uitype' => 1001,
            'is_mandatory' => true,
            'is_filterable' => true,
            'placeholder' => 'e.g. Lenovo, Dell, Ubiquiti',
        ],
        'short_name' => [
            'type' => 'string',
            'label' => 'Short Name',
            'uitype' => 1001,
            'is_mandatory' => false,
            'is_filterable' => true,
            'placeholder' => 'e.g. Lenovo',
        ],
        'slug' => [
            'type' => 'string',
            'label' => 'Slug (Storefront URL)',
            'uitype' => 1001,
            'is_mandatory' => true,
            'is_filterable' => true,
            'placeholder' => 'e.g. lenovo',
        ],
        'logo_url' => [
            'type' => 'image_url',
            'label' => 'Supplier / Manufacturer Logo',
            'uitype' => 6012,
            'is_mandatory' => false,
            'is_filterable' => false,
            'placeholder' => 'https://example.com/logo.svg',
        ],
        'tax_identifier' => [
            'type' => 'string',
            'label' => 'NIP / Tax ID',
            'uitype' => 1001,
            'is_mandatory' => false,
            'is_filterable' => true,
            'placeholder' => 'PL1234567890',
        ],
        'status' => [
            'type' => 'picklist',
            'label' => 'Status',
            'uitype' => 6001,
            'is_mandatory' => true,
            'is_filterable' => true,
            'default' => 'active',
        ],
        'website' => [
            'type' => 'url',
            'label' => 'Website',
            'uitype' => 1007,
            'placeholder' => 'https://supplier.example.com',
        ],
        'email' => [
            'type' => 'email',
            'label' => 'Email Address',
            'uitype' => 1003,
            'placeholder' => 'contact@supplier.example.com',
        ],
        'phone' => [
            'type' => 'phone',
            'label' => 'Phone',
            'uitype' => 1006,
            'placeholder' => '+48 123 456 789',
        ],
        'is_public' => [
            'type' => 'boolean',
            'label' => 'Share in Online Store',
            'uitype' => 5001,
            'is_mandatory' => true,
            'is_filterable' => true,
            'default' => 1,
        ],
        'sort_order' => [
            'type' => 'integer',
            'label' => 'Storefront Sort Order',
            'uitype' => 2001,
            'is_mandatory' => false,
            'is_filterable' => true,
            'default' => 0,
        ],
        'description' => [
            'type' => 'text',
            'label' => 'Description & Presentation',
            'uitype' => 1002,
            'placeholder' => 'Short description of the supplier or brand...',
        ],
    ],
];
