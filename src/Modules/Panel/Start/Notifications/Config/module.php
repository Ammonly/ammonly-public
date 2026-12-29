<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1050,
    'name' => 'notifications',
    'label' => 'Notifications',
    'type' => 'crud',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('notifications'),
    'table_alias' => 'ntf',
    'primary_key' => 'id',
    'version' => '2.0.0',
    'route_url' => '/system/notifications',
    'api_endpoint' => '/api/v1/engine/notifications/list',
    'icon_class' => 'bi bi-bell',
    'description' => 'Scheduled notifications, promo banners, and system alerts across all tiers',
    'tier' => 'panel',
    'pack' => 'Start',
    'is_panel_managed' => true,
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'system',
        'parent_label' => 'System',
        'parent_icon' => 'bi bi-boxes',
        'label' => 'Notifications',
        'icon' => 'bi bi-bell',
        'route' => '/system/notifications',
        'sort_order' => 50,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system notifications',
        'create' => 'Create notification',
        'edit' => 'Edit notification',
        'delete' => 'Delete notification',
    ],
    'settings' => [],
    'cron' => [],
];
