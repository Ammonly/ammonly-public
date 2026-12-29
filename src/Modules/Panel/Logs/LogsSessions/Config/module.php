<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_sessions',
    'is_configuration' => true,
    'label' => 'Session Logs',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleSubTable('user_sessions'),
    'table_alias' => 'ls',
    'route_url' => '/logs/sessions',
    'api_endpoint' => '/api/v1/engine/logs_sessions/list',
    'icon_class' => 'bi bi-clock-history',
    'description' => 'Active and expired user web sessions',
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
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
