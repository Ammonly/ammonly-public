<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'tickets',
    'label' => 'Tickets',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('tickets'),
    'table_alias' => 'tck',
    'route_url' => '/tickets',
    'api_endpoint' => '/api/v1/engine/tickets/list',
    'icon_class' => 'bi bi-ticket-detailed',
    'description' => 'Service ticket, incident, and Helpdesk management module',
    'tier' => 'workspace',
    'pack' => 'Support',
    'allowed_profiles' => ['workspace'],
    'prefix' => array (
      'code' => 'TICK',
      'field_key' => 'ticket_no',
      'pattern' => 'TICK/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'helpdesk',
        'parent_label' => 'Helpdesk',
        'parent_icon' => 'bi bi-headset',
        'sort_order' => 10,
        'label' => 'Tickets',
        'icon' => 'bi bi-ticket-detailed',
    ],
    'has_list' => true,
    'has_grid' => true,
    'has_kanban' => true,
    'default_view' => 'list',
    'dependencies' => ['contracts'],
    'permissions' => array (
      'access' => 'Access tickets module',
      'create' => 'Create new ticket',
      'edit' => 'Edit existing ticket',
      'delete' => 'Delete ticket',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
