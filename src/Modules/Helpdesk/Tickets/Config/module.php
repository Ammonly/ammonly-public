<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 2050,
    'name' => 'tickets',
    'label' => 'Tickets',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('tickets'),
    'table_alias' => 'tck',
    'route_url' => '/tickets',
    'api_endpoint' => '/api/v1/engine/tickets/list',
    'icon_class' => 'bi bi-ticket-detailed',
    'description' => 'Customer support tickets, technical incidents, and inquiries for Helpdesk',
    'tier_id' => 2,
    'tier' => 'helpdesk',
    'allowed_profiles' => ['helpdesk'],
    'prefix' => [
        'code' => 'TICK',
        'field_key' => 'ticket_no',
        'pattern' => 'TICK/{YYYY}/{NR}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'helpdesk_tickets',
        'parent_label' => 'Helpdesk',
        'parent_icon' => 'bi bi-headset',
        'sort_order' => 10,
        'label' => 'Tickets',
        'icon' => 'bi bi-ticket-detailed',
    ],
    'has_list' => 1,
    'has_grid' => 1,
    'has_kanban' => true,
    'default_view' => 'list',
];
