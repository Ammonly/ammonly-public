<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\ShippingMethods\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 135,
    'name'             => 'cms_shipping_methods',
    'is_configuration' => true,
    'label'            => 'Shipping Methods',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('shipping_methods'),
    'table_alias'      => 'sshp',
    'route_url'        => '/settings/shipping-methods',
    'api_endpoint'     => '/api/v1/engine/cms_shipping_methods/list',
    'icon_class'       => 'bi bi-truck',
    'description'      => 'Storefront shipping methods, carrier rates, parcel lockers, and country rules',
    'tier'             => 'cms',
    'pack' => 'Ecommerce',
    'allowed_profiles' => ['panel', 'cms'],
    'menu'             => [
        'parent'       => 'finance',
        'parent_label' => 'Finance',
        'parent_icon'  => 'bi bi-cash-coin',
        'sort_order'   => 40,
        'label'        => 'Shipping Methods',
        'icon'         => 'bi bi-truck',
    ],
    'permissions'      => [
        'access' => 'Browse and manage storefront shipping methods',
        'create' => 'Create new storefront shipping method',
        'edit'   => 'Edit storefront shipping method rates and rules',
        'delete' => 'Delete storefront shipping method',
    ],
];
