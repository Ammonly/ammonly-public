<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 134,
    'name'             => 'cms_checkout',
    'label'            => 'CMS Checkout',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('orders'),
    'table_alias'      => 'ord',
    'route_url'        => '/checkout',
    'icon_class'       => 'bi bi-credit-card',
    'description'      => 'CMS checkout, B2B/B2C order placement and confirmations',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
];
