<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\LookbookHotspots\Presentation\Block\LookbookHotspotsWidgetBlock;

return [
    'key'              => 'lookbook_hotspots',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'structured_params',
    'label'            => 'Shop-the-Look Product Hotspots',
    'summary'          => 'Interactive Shop-the-Look image with accessible product hotspot pins and popovers.',
    'icon'             => 'bi bi-bullseye',
    'block_class'      => LookbookHotspotsWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\LookbookHotspotsWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\LookbookHotspotsWidgetBlock',
        'LookbookHotspotsWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => LookbookHotspotsWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'eyebrow'   => ['uitype' => 1001, 'label' => 'Eyebrow Label', 'default' => '', 'max_length' => 80],
        'image_url' => ['uitype' => 1009, 'label' => 'Local Lookbook Image Path', 'default' => ''],
        'image_alt' => ['uitype' => 1001, 'label' => 'Image Alt Text', 'default' => '', 'max_length' => 191],
    ],
];
