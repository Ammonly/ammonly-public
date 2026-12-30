<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\CmsB2bControls\Presentation\Block\CmsB2bControlsPluginBlock;

return [
    'key'              => 'b2b_controls',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'system_shell',
    'label'            => 'B2B Net/Gross & Currency Controls',
    'summary'          => 'Built-in B2B net/gross price toggle and currency selector.',
    'icon'             => 'bi bi-briefcase',
    'block_class'      => CmsB2bControlsPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\CmsB2bControlsPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\CmsB2bControlsPluginBlock',
    ],
    'variants'         => CmsB2bControlsPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'show_price_mode_toggle' => ['uitype' => 5001, 'label' => 'Show Net/Gross Toggle', 'default' => 1],
        'show_currency_select'   => ['uitype' => 5001, 'label' => 'Show Currency Selector', 'default' => 1],
    ],
];
