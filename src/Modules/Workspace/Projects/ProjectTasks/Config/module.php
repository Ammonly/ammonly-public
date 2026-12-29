<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'project_tasks',
    'label' => 'Tasks',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('project_tasks'),
    'table_alias' => 'tsk',
    'route_url' => '/project-tasks',
    'api_endpoint' => '/api/v1/engine/project_tasks/list',
    'icon_class' => 'bi bi-check2-square',
    'description' => 'Detailed work package and project task tracking',
    'tier' => 'workspace',
    'pack' => 'Projects',
    'allowed_profiles' => ['workspace'],
    'menu' => [
        'parent' => 'projects',
        'parent_label' => 'Projects',
        'parent_icon' => 'bi bi-kanban',
        'label' => 'Tasks',
        'icon' => 'bi bi-check2-square',
        'sort_order' => 20,
    ],
    'dependencies' => ['projects', 'project_stages'],
    'permissions' => [
        'access' => 'Access project_tasks module',
        'create' => 'Create project_tasks record',
        'edit' => 'Edit project_tasks record',
        'delete' => 'Delete project_tasks record',
    ],
    'settings' => [],
    'cron' => [],
];
