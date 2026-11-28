<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 109,
    'name'             => 'process_targets',
    'label'            => 'Process Targets',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => 'c_mod_process_targets_records',
    'table_alias'      => 'ptg',
    'route_url'        => '/process-targets',
    'api_endpoint'     => '/htmx/engine/process_targets/list',
    'icon_class'       => 'bi bi-flag-fill',
    'description'      => 'Declarative quotas and KPI targets for any process-enabled module',
    'tier'             => 'crm',
    'allowed_profiles' => ['crm', 'helpdesk'],
    'prefix'           => [
        'code'          => 'PT',
        'field_key'     => 'target_code',
        'pattern'       => 'PT/{YYYY}/{NR}',
        'leading_zeros' => 4,
    ],
    'menu'             => [
        'parent'       => 'sales',
        'parent_label' => 'Sales',
        'parent_icon'  => 'bi bi-briefcase',
        'sort_order'   => 60,
        'label'        => 'Process Targets',
        'icon'         => 'bi bi-flag-fill',
    ],
    'dependencies'     => [],
    'permissions'      => [
        'access' => 'Access process targets module',
        'create' => 'Create process target',
        'edit'   => 'Edit process target',
        'delete' => 'Delete process target',
    ],
    'settings'         => [],
    'cron'             => [],
];
