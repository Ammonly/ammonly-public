<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'cms_wishlist',
    'label' => 'CMS Wishlist',
    'type' => 'dynamic',
    'tier' => 'cms',
    'pack' => 'Ecommerce',
    'schema_only' => true,
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('wishlist'),
    'table_alias' => 'wl',
    'route_url' => '/cms/wishlist',
    'api_endpoint' => '/api/v1/cms/wishlist',
    'icon_class' => 'bi bi-heart',
    'description' => 'Customer and guest product wishlist persistence',
    'allowed_profiles' => ['cms'],
    'has_list' => 0,
    'has_grid' => 0,
];
