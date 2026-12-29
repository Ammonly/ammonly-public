<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'about_licenses',
    'is_configuration' => true,
    'label' => 'License',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'route_url' => '/about/licenses',
    'api_endpoint' => '/api/v1/engine/about_licenses/list',
    'icon_class' => 'bi bi-file-earmark-code',
    'description' => 'Ammonly system license terms',
    'tier' => 'panel',
    'pack' => 'Server',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-info-circle',
        'sort_order' => 10,
        'label' => 'License',
        'icon' => 'bi bi-file-earmark-code',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access system licenses information',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
