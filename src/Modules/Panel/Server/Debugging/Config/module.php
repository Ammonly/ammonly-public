<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 115,
    'name' => 'system_debugging',
    'is_configuration' => true,
    'label' => 'Debugging & Logs',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => null,
    'table_alias' => null,
    'route_url' => '/system/debugging',
    'api_endpoint' => '/api/v1/debugging/tiers',
    'icon_class' => 'bi bi-bug',
    'description' => 'System-wide debugging verbosity management, timer safety controls, and tier log viewer',
    'tier_id' => 1,
    'tier' => 'panel',
    'pack' => 'Server',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'server',
        'parent_label' => 'Server',
        'parent_icon' => 'bi bi-server',
        'sort_order' => 40,
        'label' => 'Debugging',
        'icon' => 'bi bi-bug',
    ],
    'has_list' => 0,
    'has_grid' => 0,
    'default_view' => 'dashboard',
];
