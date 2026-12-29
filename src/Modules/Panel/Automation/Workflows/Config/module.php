<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 65,
    'name' => 'workflows',
    'is_configuration' => true,
    'label' => 'Workflows',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('workflows'),
    'table_alias' => 'wf',
    'route_url' => '/automation/workflows',
    'api_endpoint' => '/api/v1/engine/workflows/list',
    'icon_class' => 'bi bi-diagram-3-fill',
    'has_list' => true,
    'has_grid' => true,
    'has_tree' => false,
    'default_view' => 'list',
    'description' => 'Automation workflow and trigger engine',
    'tier' => 'panel',
    'pack' => 'Automation',
    'allowed_profiles' => [
        'panel',
    ],
    'menu' => [
        'parent' => 'automation',
        'parent_label' => 'Automation',
        'parent_icon' => 'bi bi-robot',
        'sort_order' => 20,
        'label' => 'Workflows',
        'icon' => 'bi bi-diagram-3-fill',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access automation workflows',
      'create' => 'Create workflow',
      'edit' => 'Edit workflow',
      'delete' => 'Delete workflow',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
