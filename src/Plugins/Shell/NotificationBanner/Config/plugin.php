<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\NotificationBanner\Presentation\Block\NotificationBannerPluginBlock;

return [
    'key'              => 'notification_banner',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Active Scheduled Notifications Banner',
    'summary'          => 'Displays active scheduled notifications and storefront announcement banners.',
    'icon'             => 'bi bi-bell',
    'block_class'      => NotificationBannerPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\Start\\Notifications\\Presentation\\Block\\NotificationBannerPluginBlock',
        'App\\Modules\\Admin\\Notifications\\Presentation\\Block\\NotificationBannerPluginBlock',
    ],
    'shortcode'        => ['enabled' => true, 'aliases' => ['notifications']],
    'variants'         => ['default', 'inline_bar', 'compact'],
    'default_chrome'   => 'raw',
    'source_url'       => '/system/notifications',
    'source_label'     => 'Manage Notifications',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'limit'       => ['uitype' => 2001, 'label' => 'Max Active Banners', 'default' => 3, 'min' => 1, 'max' => 10],
        'dismissible' => ['uitype' => 5001, 'label' => 'Allow User Dismissal', 'default' => true],
    ],
];
