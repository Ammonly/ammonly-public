<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 35,
    'name' => 'dashboard',
    'label' => 'Dashboard',
    'type' => 'dynamic',
    'tier' => 'workspace',
    'pack' => 'Start',
    'version' => '1.0.0',
    'route_url' => '/dashboard',
    'api_endpoint' => '/api/v1/engine/dashboard/list',
    'icon_class' => 'bi bi-speedometer2',
    'description' => 'Workspace operational dashboard with configurable Gridstack widgets',
    'allowed_profiles' => ['workspace'],
    'default_view' => 'grid',
    'has_list' => 0,
    'has_grid' => 1,
    'permissions' => ['access' => 'Access workspace dashboard'],
];
