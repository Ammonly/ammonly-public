<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Categories\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 122,
    'name'             => 'cms_categories',
    'label'            => 'CMS Categories',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('categories'),
    'table_alias'      => 'scat',
    'route_url'        => '/cms/categories',
    'icon_class'       => 'bi bi-diagram-3',
    'description'      => 'Taxonomy structure, descriptions, and banners for content, product, and service categories',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'menu'             => [
        'parent'       => 'cms',
        'parent_label' => 'CMS',
        'parent_icon'  => 'bi bi-diagram-3',
        'sort_order'   => 15,
        'label'        => 'Categories',
        'icon'         => 'bi bi-diagram-3',
    ],
    'permissions'      => [
        'access' => 'Browse and manage CMS categories',
        'create' => 'Create new CMS category',
        'edit'   => 'Edit CMS category details and media',
        'delete' => 'Delete CMS category',
    ],
];
