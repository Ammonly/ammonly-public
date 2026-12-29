<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 116,
    'name' => 'system_updates',
    'is_configuration' => true,
    'label' => 'Updates',
    'type' => 'dynamic',
    'version' => '0.0.1',
    'table_name' => null,
    'table_alias' => null,
    'route_url' => '/system/updates',
    'api_endpoint' => '/api/v1/system/updates',
    'icon_class' => 'bi bi-cloud-arrow-up',
    'description' => 'Manual ZIP package updater, per-tier installation serial numbers, and release history',
    'tier_id' => 1,
    'tier' => 'panel',
    'pack' => 'Server',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'about',
        'parent_label' => 'About',
        'parent_icon' => 'bi bi-info-circle',
        'sort_order' => 30,
        'label' => 'Updates',
        'icon' => 'bi bi-cloud-arrow-up',
    ],
    'has_list' => 0,
    'has_grid' => 0,
    'default_view' => 'dashboard',
];
