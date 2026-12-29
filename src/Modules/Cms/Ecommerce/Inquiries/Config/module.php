<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 129,
    'name' => 'cms_inquiries',
    'label' => 'Product Inquiries',
    'type' => 'crud',
    'version' => '1.1.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('product_chats'),
    'table_alias' => 'sinq',
    'route_url' => '/cms/account/inquiries',
    'icon_class' => 'bi bi-chat-square-text',
    'description' => 'Storefront customer product inquiries and conversations',
    'has_list' => false,
    'has_grid' => false,
    'assets' => ['disable_engine_create' => true],
    'tier' => 'cms',
    'pack' => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Manage storefront product inquiry chats',
    ],
];
