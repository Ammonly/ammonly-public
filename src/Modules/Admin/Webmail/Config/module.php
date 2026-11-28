<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 56,
    'name' => 'webmail',
    'label' => 'Webmail Client',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'route_url' => '/mail',
    'api_endpoint' => '/htmx/mail/folders',
    'icon_class' => 'bi bi-envelope-open',
    'description' => 'Webmail mail client for reading, sending, and managing emails',
    'tier' => 'panel',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'group_mail',
        'parent_label' => 'Mail',
        'parent_icon' => 'bi bi-envelope',
        'sort_order' => 5,
        'label' => 'Webmail Client',
        'icon' => 'bi bi-envelope-open',
    ],
    'dependencies' => ['user_mailboxes'],
    'permissions' => [
        'access' => 'Access webmail client',
    ],
    'settings' => [],
    'cron' => [],
];
