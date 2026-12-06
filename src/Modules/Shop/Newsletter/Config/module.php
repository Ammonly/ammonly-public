<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 130,
    'name'             => 'shop_newsletter',
    'label'            => 'Storefront Newsletter',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('shop')->prefix() . 'mod_newsletter_subscriptions',
    'table_alias'      => 'snwl',
    'route_url'        => '/shop/newsletter/unsubscribe',
    'icon_class'       => 'bi bi-envelope-paper',
    'description'      => 'Independent storefront newsletter plugin, DOI tokens, and GDPR consent logs',
    'tier'             => 'shop',
    'allowed_profiles' => ['shop'],
    'menu'             => null,
    'dependencies'     => [],
    'permissions'      => [
        'access' => 'Manage storefront newsletter subscriptions',
    ],
];
