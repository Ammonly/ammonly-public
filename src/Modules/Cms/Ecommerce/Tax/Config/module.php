<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'cms_tax',
    'label' => 'CMS Tax & VIES',
    'type' => 'dynamic',
    'tier' => 'cms',
    'pack' => 'Ecommerce',
    'auto_install' => false,
    'version' => '1.0.0',
    'route_url' => '/cms/tax',
    'api_endpoint' => '/api/v1/cms/tax/calculate',
    'icon_class' => 'bi bi-percent',
    'description' => 'EU OSS tax determination, VIES VAT validation, and KSeF FA(3) draft calculator',
    'allowed_profiles' => ['cms'],
    'has_list' => 0,
    'has_grid' => 0,
];
