<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 18,
    'name' => 'maps',
    'label' => 'Map',
    'type' => 'dynamic',
    'tier' => 'panel',
    'pack' => 'Start',
    'version' => '1.0.0',
    'table_name' => null,
    'table_alias' => null,
    'route_url' => '/maps',
    'api_endpoint' => '/api/v1/maps',
    'icon_class' => 'bi bi-geo-alt',
    'description' => 'Control-plane GIS map, IP geolocation, and geocoding cache',
    'allowed_profiles' => ['panel'],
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
    'permissions' => ['access' => 'Access maps GIS interface', 'geocode' => 'Geocode addresses'],
];
