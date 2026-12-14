<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$costInvoicesIcon = 'bi bi-file-earmark-arrow-down';

return [
    'id' => 72,
    'name' => 'cost_invoices',
    'label' => 'Purchase Invoices',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('cost_invoices'),
    'table_alias' => 'cinv',
    'route_url' => '/cost-invoices',
    'api_endpoint' => '/api/v1/engine/cost_invoices/list',
    'icon_class' => $costInvoicesIcon,
    'description' => 'Inbound purchase and cost e-invoices (KSeF Subject2 FA(3)) registry and visualization',
    'tier_id' => 3,
    'tier' => 'crm',
    'allowed_profiles' => ['crm'],
    'prefix' => [
        'code' => 'CINV',
        'field_key' => 'internal_number',
        'pattern' => 'CINV/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'accounting',
        'parent_label' => 'Accounting',
        'parent_icon' => 'bi bi-calculator',
        'sort_order' => 20,
        'label' => 'Purchase Invoices',
        'icon' => $costInvoicesIcon,
    ],
    'dependencies' => ['suppliers', 'companies'],
    'permissions' => [
        'access' => 'Access purchase invoices registry',
        'create' => 'Import or register purchase invoice',
        'edit' => 'Update purchase invoice metadata',
        'delete' => 'Archive purchase invoice',
    ],
    'settings' => [],
    'cron' => [],
];
