<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_audit_actions',
    'is_configuration' => true,
    'label' => 'Actions Audit',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('audit_actions'),
    'table_alias' => 'aa',
    'route_url' => '/logs/audit/actions',
    'api_endpoint' => '/api/v1/engine/logs_audit_actions/list',
    'icon_class' => 'bi bi-lightning-charge',
    'description' => 'Audit log for executed actions and generated files',
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'label' => 'Actions Audit',
        'icon' => 'bi bi-lightning-charge',
        'sort_order' => 58,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access logs_audit_actions module',
    ],
    'settings' => [],
    'cron' => [],
];
