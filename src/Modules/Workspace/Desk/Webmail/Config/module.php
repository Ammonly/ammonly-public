<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 56,
    'name' => 'webmail',
    'label' => 'Mail Client',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'route_url' => '/mail',
    'api_endpoint' => '/htmx/mail/folders',
    'icon_class' => 'bi bi-envelope-open',
    'description' => 'Webmail mail client for reading, sending, and managing emails',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'allowed_profiles' => ['workspace'],
    'menu' => [
        'parent' => 'tools',
        'parent_label' => 'Tools',
        'parent_icon' => 'bi bi-tools',
        'sort_order' => 60,
        'label' => 'Mail',
        'icon' => 'bi bi-inboxes',
    ],
    'dependencies' => ['user_mailboxes'],
    'permissions' => [
        'access' => 'Access webmail client',
    ],
    'settings' => [],
    'cron' => [],
];
