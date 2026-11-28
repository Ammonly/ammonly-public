<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-journal-text';

return [
    'name' => 'logs_auth',
    'label' => 'Auth Logs',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::Panel->logsTable('user_auth'),
    'table_alias' => 'la',
    'route_url' => '/logs/auth',
    'api_endpoint' => '/htmx/engine/logs_auth/list',
    'icon_class' => $icon,
    'description' => 'User authentication security logs',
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
        'parent_icon' => $icon,
        'sort_order' => 20,
        'label' => 'Auth Logs',
        'icon' => $icon,
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access auth logs',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
