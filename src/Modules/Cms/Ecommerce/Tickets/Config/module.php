<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 142,
    'name'             => 'cms_tickets',
    'label'            => 'Support Tickets',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('tickets'),
    'table_alias'      => 'stck',
    'route_url'        => '/cms/account/tickets',
    'api_endpoint'     => '/api/v1/cms/account/tickets',
    'icon_class'       => 'bi bi-life-preserver',
    'description'      => 'Unified CMS customer support tickets, returns, and RMA claims synchronized with Workspace',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'has_list'         => 0,
    'has_grid'         => 0,
    'assets'           => ['disable_engine_create' => true],
];
