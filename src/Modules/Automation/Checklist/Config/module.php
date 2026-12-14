<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 108,
    'name' => 'checklist',
    'is_configuration' => true,
    'label' => 'Checklist',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('checklist'),
    'table_alias' => 'chk',
    'route_url' => '/automation/checklist',
    'api_endpoint' => '/api/v1/engine/checklist/list',
    'icon_class' => 'bi bi-list-check',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'default_view' => 'tree',
    'description' => 'Universal stage-based checklist and process supervision engine',
    'tier' => 'panel',
    'is_panel_managed' => true,
    'allowed_profiles' => [
        'panel',
        'helpdesk',
        'crm',
        'shop',
    ],
    'menu' => [
        'parent' => 'automation',
        'parent_label' => 'Automation',
        'parent_icon' => 'bi bi-robot',
        'sort_order' => 25,
        'label' => 'Checklist',
        'icon' => 'bi bi-list-check',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access checklist definitions',
        'create' => 'Create checklist item',
        'edit' => 'Edit checklist item',
        'delete' => 'Delete checklist item',
    ],
    'settings' => [],
    'cron' => [],
];
