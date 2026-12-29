<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 1087,
    'name'             => 'cms_catalog',
    'label'            => 'CMS Catalog',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('products'),
    'table_alias'      => 'prod',
    'route_url'        => '/products',
    'icon_class'       => 'bi bi-grid',
    'description'      => 'CMS product catalog, variants, and categories',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'menu'             => [
        'parent'       => 'cms',
        'parent_label' => 'CMS',
        'parent_icon'  => 'bi bi-grid',
        'sort_order'   => 10,
        'label'        => 'Catalog',
        'icon'         => 'bi bi-grid',
    ],
    'permissions'      => [
        'access' => 'Browse CMS catalog',
    ],
];
