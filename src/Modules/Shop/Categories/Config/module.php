<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Categories\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 122,
    'name'             => 'shop_categories',
    'label'            => 'Shop Categories',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('categories'),
    'table_alias'      => 'scat',
    'route_url'        => '/shop/categories',
    'icon_class'       => 'bi bi-diagram-3',
    'description'      => 'Taxonomy structure, descriptions, and banners for product and service categories',
    'tier'             => 'shop',
    'allowed_profiles' => [
        'shop',
    ],
    'menu'             => [
        'parent'       => 'shop',
        'parent_label' => 'Shop',
        'parent_icon'  => 'bi bi-shop',
        'sort_order'   => 15,
        'label'        => 'Categories',
        'icon'         => 'bi bi-diagram-3',
    ],
    'permissions'      => [
        'access' => 'Browse and manage shop categories',
        'create' => 'Create new shop category',
        'edit'   => 'Edit shop category details and media',
        'delete' => 'Delete shop category',
    ],
];
