<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-stopwatch';

return [
    'id' => 78,
    'name' => 'work_time',
    'label' => 'Work Time',
    'type' => 'crud',
    'archetype' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('work_time'),
    'table_alias' => 'wt',
    'route_url' => '/work-time',
    'api_endpoint' => '/api/v1/engine/work_time/list',
    'icon_class' => $icon,
    'description' => 'Work time logging and approval module for projects',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'default_view' => 'calendar',
    'has_list' => true,
    'has_grid' => true,
    'has_calendar' => true,
    'allowed_profiles' => ['workspace'],

    'prefix' => array (
      'code' => 'WT',
      'field_key' => 'subject',
      'pattern' => 'WT/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'virtual_desk',
        'parent_label' => 'Virtual Desk',
        'parent_icon' => 'bi bi-laptop',
        'sort_order' => 15,
        'label' => 'Work Time',
        'icon' => $icon,
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access work time module',
      'create' => 'Log work time',
      'edit' => 'Edit work time',
      'delete' => 'Delete work time',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
