<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 98,
    'name' => 'users',
    'is_configuration' => true,
    'label' => 'Users',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('users'),
    'table_alias' => 'husr',
    'route_url' => '/users',
    'api_endpoint' => '/api/v1/engine/users/list',
    'icon_class' => 'bi bi-person-badge',
    'description' => 'Helpdesk user accounts management module',
    'tier' => 'helpdesk',
    'allowed_profiles' => [
        'panel',
        'helpdesk',
    ],
    'default_view' => 'list',
    'has_list' => 1,
    'has_grid' => 1,
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access helpdesk users module',
        'create' => 'Create new helpdesk user',
        'edit' => 'Edit helpdesk user',
        'delete' => 'Delete helpdesk user',
    ],
    'settings' => [],
    'cron' => [],
];
