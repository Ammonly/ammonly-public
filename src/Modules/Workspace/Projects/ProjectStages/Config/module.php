<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'project_stages',
    'label' => 'Stages',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('project_stages'),
    'table_alias' => 'stg',
    'route_url' => '/project-stages',
    'api_endpoint' => '/api/v1/engine/project_stages/list',
    'icon_class' => 'bi bi-diagram-2',
    'description' => 'Project milestone and stage breakdown catalog',
    'tier' => 'workspace',
    'pack' => 'Projects',
    'allowed_profiles' => ['workspace'],
    'menu' => [
        'parent' => 'projects',
        'parent_label' => 'Projects',
        'parent_icon' => 'bi bi-kanban',
        'label' => 'Stages',
        'icon' => 'bi bi-diagram-2',
        'sort_order' => 15,
    ],
    'dependencies' => ['projects'],
    'permissions' => [
        'access' => 'Access project_stages module',
        'create' => 'Create project_stages record',
        'edit' => 'Edit project_stages record',
        'delete' => 'Delete project_stages record',
    ],
    'settings' => [],
    'cron' => [],
];
