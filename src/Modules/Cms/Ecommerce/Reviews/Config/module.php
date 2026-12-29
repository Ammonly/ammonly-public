<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 131,
    'name' => 'cms_reviews',
    'label' => 'Reviews',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('reviews'),
    'table_alias' => 'rev',
    'route_url' => '/cms/reviews',
    'icon_class' => 'bi bi-star',
    'description' => 'Storefront customer reviews and ratings management',
    'tier' => 'cms',
    'pack' => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Manage storefront product reviews',
    ],
];
