<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_audit_update',
    'is_configuration' => true,
    'label' => 'Audit: Update',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('audit_update'),
    'table_alias' => 'au',
    'route_url' => '/logs/audit/update',
    'api_endpoint' => '/api/v1/engine/logs_audit_update/list',
    'icon_class' => 'bi bi-pencil',
    'description' => 'Audit log for record update operations',
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'label' => 'Audit: Update',
        'icon' => 'bi bi-pencil',
        'sort_order' => 54,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access logs_audit_update module',
    ],
    'settings' => [],
    'cron' => [],
];
