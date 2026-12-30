<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\AnnouncementBar\Presentation\Block\AnnouncementBarWidgetBlock;

return [
    'key'              => 'announcement_bar',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'banner',
    'editor_archetype' => 'structured_params',
    'label'            => 'Announcement Bar',
    'summary'          => 'Top storefront announcement strip with rotating messages, dismiss, shipping & CTA.',
    'icon'             => 'bi bi-broadcast',
    'block_class'      => AnnouncementBarWidgetBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Cms\\Start\\Banners\\Presentation\\Block\\AnnouncementBarWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\AnnouncementBarWidgetBlock',
    ],
    'variants'         => AnnouncementBarWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'pill_text' => [
            'uitype' => 1001, 'label' => 'Badge Pill Text', 'default' => '', 'max_length' => 60,
        ],
        'pill_icon' => [
            'uitype' => 1001, 'label' => 'Badge Pill Icon', 'default' => 'bi bi-stars', 'max_length' => 60,
        ],
        'message' => [
            'uitype' => 1001, 'label' => 'Primary Message', 'default' => '', 'max_length' => 255,
        ],
        'cta_label' => ['uitype' => 1001, 'label' => 'CTA Label', 'default' => '', 'max_length' => 80],
        'cta_url'   => ['uitype' => 1009, 'label' => 'CTA URL', 'default' => ''],
        'dismissible' => ['uitype' => 5001, 'label' => 'Dismissible', 'default' => 1],
        'rotate_ms' => [
            'uitype' => 2001, 'label' => 'Rotation Interval (ms)', 'default' => 5000, 'min' => 1500, 'max' => 60000,
        ],
        'free_shipping_threshold' => ['uitype' => 2002, 'label' => 'Free Shipping Threshold', 'default' => 0],
        'countdown_until' => [
            'uitype' => 1001, 'label' => 'Countdown UTC Deadline', 'default' => '', 'max_length' => 40,
        ],
    ],
];
