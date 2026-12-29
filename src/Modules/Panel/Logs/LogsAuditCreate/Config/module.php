<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'logs_audit_create',
    'is_configuration' => true,
    'label' => 'Audit: Create',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('audit_create'),
    'table_alias' => 'ac',
    'route_url' => '/logs/audit/create',
    'api_endpoint' => '/api/v1/engine/logs_audit_create/list',
    'icon_class' => 'bi bi-plus-circle',
    'description' => 'Audit log for record creation operations',
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-journal-text',
        'sort_order' => 50,
        'label' => 'Audit: Create',
        'icon' => 'bi bi-plus-circle',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access audit create logs',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
