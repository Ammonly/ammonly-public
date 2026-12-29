<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_audit_read',
    'is_configuration' => true,
    'label' => 'Audit: Read',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('audit_read'),
    'table_alias' => 'ar',
    'route_url' => '/logs/audit/read',
    'api_endpoint' => '/api/v1/engine/logs_audit_read/list',
    'icon_class' => 'bi bi-eye',
    'description' => 'Audit log for record read operations',
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'label' => 'Audit: Read',
        'icon' => 'bi bi-eye',
        'sort_order' => 52,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access logs_audit_read module',
    ],
    'settings' => [],
    'cron' => [],
];
