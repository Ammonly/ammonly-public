<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_uitypes',
    'is_configuration' => true,
    'label' => 'UiTypes',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('uitype_records'),
    'table_alias' => 'u',
    'route_url' => '/system/uitypes',
    'api_endpoint' => '/api/v1/engine/system_uitypes/list',
    'icon_class' => 'bi bi-ui-checks',
    'description' => 'UI input field types catalog',
    'id' => 3,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'sort_order' => 25,
        'label' => 'UiTypes',
        'icon' => 'bi bi-ui-checks',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access UI field types catalog',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
