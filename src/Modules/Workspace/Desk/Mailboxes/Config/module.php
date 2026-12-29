<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 57,
    'name' => 'user_mailboxes',
    'label' => 'Mailboxes',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('user_mailboxes'),
    'table_alias' => 'cmbox',
    'route_url' => '/mailboxes',
    'api_endpoint' => '/api/v1/engine/user_mailboxes/list',
    'icon_class' => 'bi bi-inboxes',
    'description' => 'User and team mailboxes configuration',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'allowed_profiles' => ['workspace'],
    'menu' => [
        'parent' => 'tools',
        'parent_label' => 'Tools',
        'parent_icon' => 'bi bi-tools',
        'label' => 'Mailboxes',
        'icon' => 'bi bi-inboxes',
        'sort_order' => 30,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access user_mailboxes module',
        'create' => 'Create user_mailboxes record',
        'edit' => 'Edit user_mailboxes record',
        'delete' => 'Delete user_mailboxes record',
    ],
    'settings' => [],
    'cron' => [],
];
