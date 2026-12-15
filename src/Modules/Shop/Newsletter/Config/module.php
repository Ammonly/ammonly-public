<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 130,
    'name'             => 'shop_newsletter',
    'label'            => 'Storefront Newsletter',
    'type'             => 'crud',
    'version'          => '2.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('newsletter'),
    'table_alias'      => 'snwl',
    'route_url'        => '/shop/newsletter/unsubscribe',
    'api_endpoint'     => '/api/v1/engine/shop_newsletter/list',
    'icon_class'       => 'bi bi-envelope-paper',
    'description'      => 'Storefront newsletter consent event ledger scoped per user owner and DOI tokens',
    'tier'             => 'shop',
    'allowed_profiles' => ['shop'],
    'menu'             => null,
    'dependencies'     => [],
    'permissions'      => [
        'access' => 'Access storefront newsletter events',
        'create' => 'Create storefront newsletter event',
        'edit'   => 'Edit storefront newsletter event',
        'delete' => 'Delete storefront newsletter event',
    ],
];
