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
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('user_mailboxes'),
    'table_alias' => 'cmbox',
    'route_url' => '/mailboxes',
    'api_endpoint' => '/api/v1/engine/user_mailboxes/list',
    'icon_class' => 'bi bi-inboxes',
    'description' => 'User and team mailboxes',
    'tier' => 'panel',
    'pack' => 'Mail',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'group_mail',
        'parent_label' => 'Mail',
        'parent_icon' => 'bi bi-envelope',
        'sort_order' => 35,
        'label' => 'Mailboxes',
        'icon' => 'bi bi-inboxes',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access user_mailboxes module',
        'create' => 'Create user mailbox',
        'edit' => 'Edit user mailbox',
        'delete' => 'Delete user mailbox',
    ],
    'settings' => [],
    'cron' => [],
];
