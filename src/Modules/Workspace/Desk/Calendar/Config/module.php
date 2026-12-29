<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'calendar',
    'label' => 'Calendar',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('calendar'),
    'table_alias' => 'cal',
    'route_url' => '/calendar',
    'api_endpoint' => '/api/v1/engine/calendar/list',
    'icon_class' => 'bi bi-calendar3',
    'description' => 'Meeting, task, and calendar event management module',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'default_view' => 'calendar',
    'has_list' => true,
    'has_grid' => false,
    'has_calendar' => true,
    'allowed_profiles' => ['workspace'],

    'menu' => [
        'parent' => 'virtual_desk',
        'parent_label' => 'Virtual Desk',
        'parent_icon' => 'bi bi-laptop',
        'sort_order' => 10,
        'label' => 'Calendar',
        'icon' => 'bi bi-calendar3',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access calendar module',
      'create' => 'Create calendar event',
      'edit' => 'Edit calendar event',
      'delete' => 'Delete calendar event',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
