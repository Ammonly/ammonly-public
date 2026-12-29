<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1220,
    'name' => 'about_libraries',
    'is_configuration' => true,
    'label' => 'Libraries',
    'type' => 'dynamic',
    'tier' => 'panel',
    'pack' => 'Server',
    'version' => '1.0.0',
    'route_url' => '/about/libraries',
    'api_endpoint' => '/api/v1/about/libraries',
    'icon_class' => 'bi bi-collection',
    'description' => 'Third-party PHP, JS, and system library inventory and SBOM viewer',
    'allowed_profiles' => ['panel'],
    'has_list' => 0,
    'has_grid' => 0,
];
