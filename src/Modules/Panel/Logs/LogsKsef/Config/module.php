<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$ksefLogsIcon = 'bi bi-cloud-check';

return [
    'id' => 1063,
    'name' => 'ksef_sync_logs',
    'label' => 'KSeF Logs',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->logsTable('ksef_sync'),
    'table_alias' => 'klog',
    'route_url' => '/logs/ksef',
    'api_endpoint' => '/api/v1/engine/ksef_sync_logs/list',
    'icon_class' => $ksefLogsIcon,
    'description' => 'KSeF 2.0 session, encryption, UPO, and synchronization progress audit log',
    'tier_id' => 1,
    'tier' => 'panel',
    'pack' => 'Logs',
    'is_panel_managed' => true,
    'is_configuration' => true,
    'allowed_profiles' => ['all'],
    'menu' => [
        'parent' => 'group_audit_logs',
        'parent_label' => 'Audit & Logs',
        'parent_icon' => 'bi bi-shield-check',
        'sort_order' => 18,
        'label' => 'KSeF Logs',
        'icon' => $ksefLogsIcon,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access KSeF synchronization progress logs',
        'retry' => 'Retry failed KSeF session or UPO download',
    ],
    'settings' => [],
    'cron' => [],
];
