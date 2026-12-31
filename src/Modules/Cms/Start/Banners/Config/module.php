<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1051,
    'name' => 'cms_banners',
    'label' => 'CMS Banners',
    'type' => 'dynamic',
    'tier' => 'cms',
    'pack' => 'Start',
    'version' => '1.0.0',
    'route_url' => '/cms/banners',
    'api_endpoint' => '/api/v1/cms/banners',
    'icon_class' => 'bi bi-images',
    'description' => 'Hero stages, promotional banners, announcement bars, and countdown blocks',
    'allowed_profiles' => ['cms'],
    'has_list' => 0,
    'has_grid' => 0,
];
