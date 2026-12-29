<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_audit_delete',
    'is_configuration' => true,
    'label' => 'Audit: Delete',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('audit_delete'),
    'table_alias' => 'ad',
    'route_url' => '/logs/audit/delete',
    'api_endpoint' => '/api/v1/engine/logs_audit_delete/list',
    'icon_class' => 'bi bi-trash',
    'description' => 'Audit log for record delete operations',
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'label' => 'Audit: Delete',
        'icon' => 'bi bi-trash',
        'sort_order' => 56,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access logs_audit_delete module',
    ],
    'settings' => [],
    'cron' => [],
];
