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
    'is_panel_managed' => true,
    'allowed_profiles' => ['all'],
    'fields' => [
        'id' => [
            'label' => 'ID',
            'uitype' => 2001,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 10,
        ],
        'title' => [
            'label' => 'Title',
            'uitype' => 1001,
            'is_mandatory' => true,
            'sort_order' => 20,
        ],
        'type' => [
            'label' => 'Type',
            'uitype' => 6001,
            'picklist_id' => 10501,
            'default_value' => 'info',
            'sort_order' => 30,
        ],
        'display_mode' => [
            'label' => 'Display Channel',
            'uitype' => 6001,
            'picklist_id' => 10502,
            'default_value' => 'banner',
            'sort_order' => 35,
        ],
        'pill_text' => [
            'label' => 'Badge / Pill Text',
            'uitype' => 1001,
            'sort_order' => 38,
        ],
        'message' => [
            'label' => 'Message',
            'uitype' => 1002,
            'is_sortable' => false,
            'sort_order' => 40,
        ],
        'cta_label' => [
            'label' => 'Action Button Label',
            'uitype' => 1001,
            'sort_order' => 45,
        ],
        'target_url' => [
            'label' => 'Target URL',
            'uitype' => 1001,
            'sort_order' => 50,
        ],
        'special_access' => [
            'label' => 'Status (Active / Hidden)',
            'uitype' => 6010,
            'picklist_id' => 80,
            'default_value' => '1',
            'sort_order' => 60,
        ],
        'publish_up' => [
            'label' => 'Show From',
            'uitype' => 4002,
            'sort_order' => 65,
        ],
        'publish_down' => [
            'label' => 'Show Until',
            'uitype' => 4002,
            'sort_order' => 70,
        ],
        'language_code' => [
            'label' => 'Language',
            'uitype' => 6001,
            'picklist_id' => 1293,
            'default_value' => '*',
            'sort_order' => 75,
        ],
        'view_access' => [
            'label' => 'Audience Visibility',
            'uitype' => 6001,
            'picklist_id' => 1280,
            'default_value' => 'guest',
            'sort_order' => 80,
        ],
        'sort_order' => [
            'label' => 'Sort Order',
            'uitype' => 2001,
            'default_value' => '10',
            'sort_order' => 85,
        ],
        'is_read' => [
            'label' => 'Read',
            'uitype' => 5001,
            'default_value' => '0',
            'sort_order' => 90,
        ],
        'created_at' => [
            'label' => 'Date',
            'uitype' => 4002,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 100,
        ],
    ],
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
