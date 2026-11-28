<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Map\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'maps',
    'label' => 'Map',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => 'p_core_geocode_cache',
    'table_alias' => 'map',
    'route_url' => '/maps',
    'api_endpoint' => '/api/v1/maps',
    'icon_class' => 'bi bi-geo-alt',
    'description' => 'Interactive GIS map, geocoding and routing module',
    'tier' => 'crm',
    'allowed_profiles' => [
        'panel',
        'helpdesk',
        'crm',
        'shop',
    ],
    'default_view' => 'list',
    'has_list' => 0,
    'has_grid' => 0,
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access maps GIS interface',
        'geocode' => 'Geocode addresses and calculate routes',
    ],
    'settings' => [],
    'cron' => [],
];
