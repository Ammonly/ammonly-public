<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-kanban';

return [
    'name' => 'projects',
    'label' => 'Projects',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('projects'),
    'table_alias' => 'prj',
    'route_url' => '/projects',
    'api_endpoint' => '/api/v1/engine/projects/list',
    'icon_class' => $icon,
    'description' => 'Project management, budget, and schedule tracking module',
    'tier' => 'workspace',
    'pack' => 'Projects',
    'allowed_profiles' => ['workspace'],
    'prefix' => array (
      'code' => 'PRJ',
      'field_key' => 'project_name',
      'pattern' => 'PRJ/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'projects',
        'parent_label' => 'Projects',
        'parent_icon' => $icon,
        'sort_order' => 10,
        'label' => 'Projects',
        'icon' => $icon,
    ],
    'dependencies' => array (
      0 => 'companies',
    ),
    'permissions' => array (
      'access' => 'Access projects module',
      'create' => 'Create new project',
      'edit' => 'Edit existing project',
      'delete' => 'Delete project',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
