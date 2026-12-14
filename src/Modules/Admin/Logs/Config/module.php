<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_api',
    'is_configuration' => true,
    'label' => 'API Logs',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('api_requests'),
    'table_alias' => 'lapi',
    'route_url' => '/system/logs-api',
    'api_endpoint' => '/api/v1/engine/logs_api/list',
    'icon_class' => 'bi bi-journal-code',
    'description' => 'API requests and responses execution logs',
    'tier' => 'panel',
    'allowed_profiles' => array (
      0 => 'panel',
      1 => 'helpdesk',
    ),
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'sort_order' => 10,
        'label' => 'API Logs',
        'icon' => 'bi bi-journal-code',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access API logs',
      'delete' => 'Delete API logs',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
