<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 132,
    'name' => 'dashboard',
    'label' => 'Dashboard',
    'type' => 'dynamic',
    'tier' => 'cms',
    'pack' => 'Start',
    'version' => '1.0.0',
    'route_url' => '/dashboard',
    'api_endpoint' => '/api/v1/engine/dashboard/list',
    'icon_class' => 'bi bi-speedometer2',
    'description' => 'CMS operations and analytics dashboard',
    'allowed_profiles' => ['cms'],
    'default_view' => 'grid',
    'has_list' => 0,
    'has_grid' => 1,
    'permissions' => ['access' => 'Access CMS dashboard'],
];
