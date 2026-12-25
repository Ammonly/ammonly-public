<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 146,
    'name' => 'shop_forms',
    'label' => 'Storefront Forms',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('form_submissions'),
    'table_alias' => 'sfrm',
    'route_url' => '/shop/newsletter/unsubscribe',
    'api_endpoint' => '/api/v1/engine/shop_forms/list',
    'icon_class' => 'bi bi-ui-checks-grid',
    'description' => 'Storefront CMS form submissions, GDPR consent snapshots, DOI tokens, and conversion counters',
    'tier' => 'shop',
    'system_key' => 'shop.shop_forms',
    'allowed_profiles' => ['panel', 'shop'],
    'has_list' => 0,
    'has_grid' => 0,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access storefront form submissions',
        'create' => 'Create storefront form submission',
        'edit' => 'Edit storefront form submission',
        'delete' => 'Delete storefront form submission',
    ],
    'settings' => [],
    'cron' => [],
];
