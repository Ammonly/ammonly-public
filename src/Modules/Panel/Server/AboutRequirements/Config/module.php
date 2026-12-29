<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'about_requirements',
    'is_configuration' => true,
    'label' => 'Requirements',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'route_url' => '/about/requirements',
    'api_endpoint' => '/api/v1/engine/about_requirements/list',
    'icon_class' => 'bi bi-cpu',
    'description' => 'System requirements and environment diagnostics dedicated view',
    'tier' => 'panel',
    'pack' => 'Server',
    'allowed_profiles' => array (
      0 => 'panel',
    ),
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-server',
        'sort_order' => 20,
        'label' => 'Requirements',
        'icon' => 'bi bi-cpu',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access system requirements diagnostics',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
