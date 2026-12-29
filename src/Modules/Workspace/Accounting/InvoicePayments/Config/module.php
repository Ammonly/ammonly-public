<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$paymentsIcon = 'bi bi-cash-coin';

return [
    'id' => 74,
    'name' => 'invoice_payments',
    'label' => 'Payments & Settlements',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('invoice_payments'),
    'table_alias' => 'ipay',
    'route_url' => '/invoice-payments',
    'api_endpoint' => '/api/v1/engine/invoice_payments/list',
    'icon_class' => $paymentsIcon,
    'description' => 'Incoming, outgoing, and refund payment settlements linked M:M to invoices, proformas, and orders',
    'tier_id' => 3,
    'tier' => 'workspace',
    'pack' => 'Accounting',
    'allowed_profiles' => ['workspace'],
    'assets' => [
        'detail_scripts' => ['/assets/engine/accounting/payment-line-settlement.js'],
    ],
    'prefix' => [
        'code' => 'PAY',
        'field_key' => 'payment_number',
        'pattern' => 'PAY/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'accounting',
        'parent_label' => 'Accounting',
        'parent_icon' => 'bi bi-calculator',
        'sort_order' => 25,
        'label' => 'Payments & Settlements',
        'icon' => $paymentsIcon,
    ],
    'dependencies' => ['invoices', 'cost_invoices', 'proforma_invoices'],
    'permissions' => [
        'access' => 'Access payments and settlements ledger',
        'create' => 'Register incoming or outgoing payment',
        'edit' => 'Update payment allocation metadata',
        'delete' => 'Cancel or archive payment entry',
    ],
    'settings' => [],
    'cron' => [],
];
