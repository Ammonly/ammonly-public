<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_sessions',
    'label' => 'Session Logs',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::Panel->prefix() . 'mod_user_sessions',
    'table_alias' => 'ls',
    'route_url' => '/logs/sessions',
    'api_endpoint' => '/htmx/engine/logs_sessions/list',
    'icon_class' => 'bi bi-clock-history',
    'description' => 'Active and expired user web sessions',
    'tier' => 'panel',
    'allowed_profiles' => [
        'panel',
        'helpdesk',
        'crm',
        'shop',
    ],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'sort_order' => 30,
        'label' => 'Session Logs',
        'icon' => 'bi bi-clock-history',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access session logs',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
