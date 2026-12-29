<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 123,
    'name'             => 'cms_orders',
    'label'            => 'Orders',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('orders'),
    'table_alias'      => 'sord',
    'route_url'        => '/cms/orders',
    'api_endpoint'     => '/api/v1/engine/cms_orders/list',
    'icon_class'       => 'bi bi-bag-check',
    'description'      => 'CMS order log and fulfillment management',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'default_view'     => 'list',
    'has_list'         => 1,
    'has_grid'         => 1,
    'assets'           => ['disable_engine_create' => true],
];
