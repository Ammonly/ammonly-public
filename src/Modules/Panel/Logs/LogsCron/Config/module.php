<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_cron',
    'is_configuration' => true,
    'label' => 'Cron Logs',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('cron'),
    'table_alias' => 'lc',
    'route_url' => '/logs/cron',
    'api_endpoint' => '/api/v1/engine/logs_cron/list',
    'icon_class' => 'bi bi-cpu',
    'description' => 'Background task runner execution logs',
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => array (
      0 => 'panel',
    ),
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'sort_order' => 40,
        'label' => 'Cron Logs',
        'icon' => 'bi bi-cpu',
    ],
    'dependencies' => ['automation_cron'],
    'permissions' => array (
      'access' => 'Access cron execution logs',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
