<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 16,
    'name' => 'users',
    'is_configuration' => true,
    'label' => 'Users',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('users'),
    'table_alias' => 'usr',
    'route_url' => '/users',
    'api_endpoint' => '/api/v1/engine/users/list',
    'icon_class' => 'bi bi-people',
    'tier' => 'crm',
    'is_panel_managed' => true,
    'tier_modules' => [
        'panel' => 'panel.users',
        'helpdesk' => 'helpdesk.users',
        'crm' => 'crm.users',
        'shop' => 'shop.users',
    ],
    'profiles' => ['panel', 'crm'],
    'allowed_profiles' => ['panel', 'crm'],
    'has_cards' => 1,
    'cards_config' => [
        'avatar_field' => 'avatar_url',
        'title_fields' => ['first_name', 'last_name'],
        'subtitle_field' => 'job_title',
        'badge_field' => 'status',
        'body_fields' => ['email', 'phone', 'username', 'locale', 'timezone'],
        'density' => 'standard',
    ],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access users module',
        'create' => 'Create user',
        'edit' => 'Edit user',
        'delete' => 'Delete user',
    ],
    'settings' => [],
    'cron' => [],
];
