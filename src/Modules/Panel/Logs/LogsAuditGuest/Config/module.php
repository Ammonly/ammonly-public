<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-person-walking';

return [
    'name' => 'logs_audit_guest',
    'is_configuration' => true,
    'label' => 'Audit: Guest',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('audit_guest'),
    'table_alias' => 'ag',
    'route_url' => '/logs/audit/guest',
    'api_endpoint' => '/api/v1/engine/logs_audit_guest/list',
    'icon_class' => $icon,
    'description' => 'Unauthenticated visitor navigation, search, and public endpoint activity log',
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'label' => 'Audit: Guest',
        'icon' => $icon,
        'sort_order' => 59,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access logs_audit_guest module',
    ],
    'settings' => [],
    'cron' => [],
];
