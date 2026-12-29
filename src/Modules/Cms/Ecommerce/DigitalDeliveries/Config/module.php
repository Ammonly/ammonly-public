<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 140,
    'name'             => 'cms_digital_deliveries',
    'label'            => 'Digital Deliveries',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('digital_deliveries'),
    'table_alias'      => 'sdig',
    'route_url'        => '/cms/account/downloads',
    'api_endpoint'     => '/api/v1/cms/digitals',
    'icon_class'       => 'bi bi-cloud-arrow-down',
    'description'      => 'CMS digital software licenses and downloadable entitlements',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'has_list'         => 0,
    'has_grid'         => 0,
];
