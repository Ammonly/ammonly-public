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
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('work_time'),
    'table_alias' => 'wt',
    'route_url' => '/work-time',
    'api_endpoint' => '/api/v1/engine/work_time/list',
    'icon_class' => $icon,
    'description' => 'Work time logging and approval module for projects',
    'tier' => 'crm',
    'default_view' => 'calendar',
    'has_list' => true,
    'has_grid' => true,
    'has_calendar' => true,
    'allowed_profiles' => array(0 => 'crm'),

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
    'sections' => array (
      0 =>
      array (
        'key' => 'basic',
        'label' => 'Basic',
        'icon' => 'bi bi-info-circle',
      ),
      1 =>
      array (
        'key' => 'additional',
        'label' => 'Additional',
        'icon' => 'bi bi-sliders',
      ),
      2 =>
      array (
        'key' => 'system',
        'label' => 'System',
        'icon' => 'bi bi-gear',
      ),
    ),
    'filters' => array (
      0 =>
      array (
        'name' => 'all',
        'label' => 'All Entries',
        'icon_class' => $icon,
        'visible_fields' =>
        array (
          0 => 'subject',
          1 => 'duration_hours',
          2 => 'start_date',
          3 => 'work_time_type',
          4 => 'status',
          5 => 'owner',
          6 => 'special_access',
        ),
        'default_sort' => 'start_date',
        'default_order' => 'DESC',
        'per_page' => 25,
        'is_default' => 1,
      ),
      1 =>
      array (
        'name' => 'my_time',
        'label' => 'My Work Time',
        'icon_class' => 'bi bi-person-check',
        'visible_fields' =>
        array (
          0 => 'subject',
          1 => 'duration_hours',
          2 => 'start_date',
          3 => 'work_time_type',
          4 => 'status',
          5 => 'special_access',
        ),
        'default_sort' => 'start_date',
        'default_order' => 'DESC',
        'per_page' => 25,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'owner',
            'operator' => 'equals_current_user',
            'value' => '',
          ),
        ),
      ),
      2 =>
      array (
        'name' => 'pending',
        'label' => 'Pending Approval',
        'icon_class' => 'bi bi-hourglass-split',
        'visible_fields' =>
        array (
          0 => 'subject',
          1 => 'duration_hours',
          2 => 'start_date',
          3 => 'work_time_type',
          4 => 'owner',
          5 => 'special_access',
        ),
        'default_sort' => 'start_date',
        'default_order' => 'ASC',
        'per_page' => 25,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'status',
            'operator' => 'equals',
            'value' => 'pending',
          ),
        ),
      ),
    ),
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
