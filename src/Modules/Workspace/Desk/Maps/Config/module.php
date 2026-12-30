<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 36,
    'name' => 'maps',
    'label' => 'Map',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => null,
    'table_alias' => null,
    'route_url' => '/maps',
    'api_endpoint' => '/api/v1/maps',
    'icon_class' => 'bi bi-geo-alt',
    'description' => 'Interactive GIS map, geocoding and routing module',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'allowed_profiles' => ['workspace'],
    'default_view' => 'list',
    'has_list' => 0,
    'has_grid' => 0,
    'assets' => [
        'shell_scripts'     => [
            '/assets/modules/map/address-autocomplete.js',
            '/assets/modules/map/gps-picker.js',
        ],
        'also_when_modules' => ['companies', 'contacts'],
    ],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access maps GIS interface',
        'geocode' => 'Geocode addresses and calculate routes',
    ],
    'settings' => [],
    'cron' => [],
];
