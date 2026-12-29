<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'cms_settings',
    'label' => 'CMS Settings',
    'type' => 'dynamic',
    'tier' => 'cms',
    'pack' => 'Start',
    'version' => '1.0.0',
    'route_url' => '/cms/settings',
    'api_endpoint' => '/api/v1/cms/settings',
    'icon_class' => 'bi bi-sliders',
    'description' => 'CMS runtime shell, layout positions, theme dispatcher, privacy, and shared vault',
    'allowed_profiles' => ['cms'],
    'has_list' => 0,
    'has_grid' => 0,
];
