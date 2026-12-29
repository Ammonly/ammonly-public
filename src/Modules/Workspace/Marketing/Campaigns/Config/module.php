<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 105,
    'name' => 'campaigns',
    'label' => 'Campaigns',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('campaigns'),
    'table_alias' => 'cmpg',
    'route_url' => '/campaigns',
    'api_endpoint' => '/api/v1/engine/campaigns/list',
    'icon_class' => 'bi bi-megaphone',
    'description' => 'Multi-channel marketing campaigns, budgets, goals, and audience participation module',
    'tier' => 'workspace',
    'pack' => 'Marketing',
    'allowed_profiles' => ['workspace'],
    'has_kanban' => 1,
    'kanban_field_name' => 'campaign_status',
    'prefix' => [
        'code' => 'CMP',
        'field_key' => 'campaign_no',
        'pattern' => 'CMP/{YYYY}/{NR}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'marketing',
        'parent_label' => 'Marketing',
        'parent_icon' => 'bi bi-megaphone',
        'sort_order' => 5,
        'label' => 'Campaigns',
        'icon' => 'bi bi-megaphone',
    ],
    'dependencies' => ['contacts'],
    'permissions' => [
        'access' => 'Access campaigns module',
        'create' => 'Create campaign',
        'edit' => 'Edit campaign',
        'delete' => 'Delete campaign',
    ],
    'settings' => [],
    'cron' => [],
];
