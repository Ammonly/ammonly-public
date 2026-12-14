<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$contractsIcon = 'bi bi-file-earmark-check';

return [
    'id' => 2051,
    'name' => 'contracts',
    'label' => 'Contracts',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('contracts'),
    'table_alias' => 'ctr',
    'route_url' => '/contracts',
    'api_endpoint' => '/api/v1/engine/contracts/list',
    'icon_class' => $contractsIcon,
    'description' => 'Support contracts, service packages, and SLA agreements catalog for Helpdesk',
    'tier_id' => 2,
    'tier' => 'helpdesk',
    'allowed_profiles' => ['helpdesk'],
    'prefix' => [
        'code' => 'CTR',
        'field_key' => 'contract_no',
        'pattern' => 'CTR/{YYYY}/{NR}',
        'leading_zeros' => 4,
    ],
    'menu' => [
        'parent' => 'helpdesk_contracts',
        'parent_label' => 'Contracts & SLA',
        'parent_icon' => $contractsIcon,
        'sort_order' => 20,
        'label' => 'Contracts',
        'icon' => $contractsIcon,
    ],
    'has_list' => 1,
    'has_grid' => 1,
    'default_view' => 'list',
];
