<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'taxes',
    'is_configuration' => true,
    'label' => 'Taxes & VAT',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => 'p_mod_tax_rates_records',
    'table_alias' => 'tx',
    'route_url' => '/settings/taxes',
    'api_endpoint' => '/htmx/tax/tab-rates',
    'icon_class' => 'bi bi-receipt-cutoff',
    'description' => 'Tax rates, multi-tax groups, determination rules and VAT settings',
    'tier' => 'panel',
    'allowed_profiles' => [
        'panel',
        'helpdesk',
        'crm',
    ],
    'menu' => [
        'parent' => 'settings',
        'parent_label' => 'Settings',
        'parent_icon' => 'bi bi-gear',
        'sort_order' => 20,
        'label' => 'Taxes & VAT',
        'icon' => 'bi bi-receipt-cutoff',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access taxes',
      'create' => 'Create tax rate',
      'edit' => 'Edit tax rate',
      'delete' => 'Delete tax rate',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
