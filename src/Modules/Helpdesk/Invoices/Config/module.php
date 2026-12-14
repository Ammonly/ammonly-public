<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$helpdeskInvoicesIcon = 'bi bi-receipt-cutoff';

return [
    'id' => 2070,
    'name' => 'invoices',
    'label' => 'Invoices',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('invoices'),
    'table_alias' => 'hinv',
    'route_url' => '/invoices',
    'api_endpoint' => '/api/v1/engine/invoices/list',
    'icon_class' => $helpdeskInvoicesIcon,
    'description' => 'Shared customer billing statements and e-invoice visualizations in Helpdesk portal',
    'tier_id' => 2,
    'tier' => 'helpdesk',
    'allowed_profiles' => ['helpdesk'],
    'menu' => [
        'parent' => 'group_clients',
        'parent_label' => 'Customers',
        'parent_icon' => 'bi bi-building',
        'sort_order' => 20,
        'label' => 'Invoices',
        'icon' => $helpdeskInvoicesIcon,
    ],
    'has_list' => 1,
    'has_grid' => 1,
    'default_view' => 'list',
];
