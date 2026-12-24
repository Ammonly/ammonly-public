<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 144,
    'name'             => 'shop_leads',
    'label'            => 'B2B Lead Submissions',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('lead_submissions'),
    'table_alias'      => 'sled',
    'route_url'        => '/shop-leads',
    'api_endpoint'     => '/api/v1/engine/shop_leads/list',
    'icon_class'       => 'bi bi-person-plus',
    'description'      => 'Storefront B2B lead and partner inquiry submissions synchronized with CRM via Panel',
    'tier'             => 'shop',
    'allowed_profiles' => ['shop'],
    'menu'             => null,
    'dependencies'     => [],
    'permissions'      => [
        'access' => 'Access storefront B2B lead submissions',
        'create' => 'Create storefront B2B lead submission',
        'edit'   => 'Edit storefront B2B lead submission',
        'delete' => 'Delete storefront B2B lead submission',
    ],
];
