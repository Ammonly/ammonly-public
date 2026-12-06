<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 131,
    'name' => 'shop_reviews',
    'label' => 'Reviews',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('reviews'),
    'table_alias' => 'rev',
    'route_url' => '/shop/reviews',
    'icon_class' => 'bi bi-star',
    'description' => 'Storefront customer reviews and ratings management',
    'tier' => 'shop',
    'allowed_profiles' => ['shop'],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Manage storefront product reviews',
    ],
];
