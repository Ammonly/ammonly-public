<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 120,
    'name'             => 'cms_products',
    'label'            => 'CMS Products',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('products'),
    'table_alias'      => 'sprod',
    'route_url'        => '/cms/products',
    'api_endpoint'     => '/api/v1/engine/cms_products/list',
    'icon_class'       => 'bi bi-box-seam',
    'description'      => 'Catalog of products available for online sale',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'default_view'     => 'list',
    'has_list'         => 1,
    'has_grid'         => 1,
];
