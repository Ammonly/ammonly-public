<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$proformaIcon = 'bi bi-file-earmark-ruled';

return [
    'id' => 73,
    'name' => 'proforma_invoices',
    'label' => 'Proforma Invoices',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('proforma_invoices'),
    'table_alias' => 'pro',
    'route_url' => '/proforma-invoices',
    'api_endpoint' => '/api/v1/engine/proforma_invoices/list',
    'icon_class' => $proformaIcon,
    'description' => 'Commercial pre-payment proforma documents convertible into statutory ZAL or VAT invoices',
    'tier_id' => 3,
    'tier' => 'workspace',
    'pack' => 'Accounting',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'proforma_status',
    'prefix' => [
        'code' => 'PRO',
        'field_key' => 'proforma_number',
        'pattern' => 'PRO/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'accounting',
        'parent_label' => 'Accounting',
        'parent_icon' => 'bi bi-calculator',
        'sort_order' => 15,
        'label' => 'Proforma Invoices',
        'icon' => $proformaIcon,
    ],
    'dependencies' => ['companies', 'contacts', 'quotes', 'orders', 'invoices'],
    'permissions' => [
        'access' => 'Access proforma invoices module',
        'create' => 'Create new proforma document',
        'edit' => 'Edit proforma document',
        'delete' => 'Archive or cancel proforma document',
    ],
    'settings' => [],
    'cron' => [],
];
