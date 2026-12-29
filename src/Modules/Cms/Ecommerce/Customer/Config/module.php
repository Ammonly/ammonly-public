<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 125,
    'name'             => 'users',
    'is_configuration' => true,
    'label'            => 'Users',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('users'),
    'table_alias'      => 'susr',
    'route_url'        => '/users',
    'api_endpoint'     => '/api/v1/engine/users/list',
    'icon_class'       => 'bi bi-people',
    'description'      => 'Registered B2B and B2C customers in CMS',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['panel', 'cms'],
    'default_view'     => 'list',
    'has_list'         => 1,
    'has_grid'         => 1,
    'menu'             => null,
    'dependencies'     => [],
    'permissions'      => [
        'access' => 'Browse registered CMS customers',
    ],
];
