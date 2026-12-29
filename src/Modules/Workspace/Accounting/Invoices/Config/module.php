<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$invoicesIcon = 'bi bi-receipt-cutoff';

return [
    'id' => 70,
    'name' => 'invoices',
    'label' => 'Invoices',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('invoices'),
    'table_alias' => 'inv',
    'route_url' => '/invoices',
    'api_endpoint' => '/api/v1/engine/invoices/list',
    'icon_class' => $invoicesIcon,
    'description' => 'Sales e-invoices (FA(3)), named consumer invoices, advances, corrections, and visualizations',
    'tier_id' => 3,
    'tier' => 'workspace',
    'pack' => 'Accounting',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'invoice_status',
    'assets' => [
        'supports_ksef_sync' => true,
        'supports_ksef_qr_scan' => true,
        'ksef_inbound_sync' => false,
        'grid_scripts' => ['/assets/engine/ksef/ksef-modals.js'],
        'detail_scripts' => ['/assets/engine/ksef/ksef-modals.js'],
    ],
    'prefix' => [
        'code' => 'INV',
        'field_key' => 'invoice_number',
        'pattern' => '{PREFIX}/{picklist:buyer_entity_type}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'accounting',
        'parent_label' => 'Accounting',
        'parent_icon' => 'bi bi-calculator',
        'sort_order' => 10,
        'label' => 'Invoices',
        'icon' => $invoicesIcon,
    ],
    'dependencies' => ['companies', 'contacts', 'orders'],
    'permissions' => [
        'access' => 'Access sales invoices module',
        'create' => 'Create new draft invoice',
        'edit' => 'Edit draft or unapproved invoice',
        'delete' => 'Cancel or archive draft invoice',
    ],
    'settings' => [],
    'cron' => [],
];
