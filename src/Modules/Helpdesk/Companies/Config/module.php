<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 2039,
    'name' => 'companies',
    'label' => 'Companies',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('companies'),
    'table_alias' => 'cmp',
    'route_url' => '/companies',
    'api_endpoint' => '/api/v1/engine/companies/list',
    'icon_class' => 'bi bi-building',
    'description' => 'Customer companies, branches, and client organizations catalog for Helpdesk',
    'tier_id' => 2,
    'tier' => 'helpdesk',
    'allowed_profiles' => ['helpdesk'],
    'menu' => [
        'parent' => 'helpdesk_crm',
        'parent_label' => 'CRM',
        'parent_icon' => 'bi bi-people',
        'sort_order' => 10,
        'label' => 'Companies',
        'icon' => 'bi bi-building',
    ],
    'has_list' => 1,
    'has_grid' => 1,
    'default_view' => 'list',
];
