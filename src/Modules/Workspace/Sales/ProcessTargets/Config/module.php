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
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('process_targets'),
    'table_alias'      => 'ptg',
    'route_url'        => '/process-targets',
    'api_endpoint'     => '/api/v1/engine/process_targets/list',
    'icon_class'       => 'bi bi-flag-fill',
    'description'      => 'Declarative quotas and KPI targets for any process-enabled module',
    'tier'             => 'workspace',
    'pack' => 'Sales',
    'allowed_profiles' => ['workspace'],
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
        'sort_order'   => 40,
        'label'        => 'Sales Targets',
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
