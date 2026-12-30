<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\AccessibilityControls\Presentation\Block\AccessibilityControlsPluginBlock;

return [
    'key'              => 'a11y_controls',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Accessibility & Contrast Controls',
    'summary'          => 'Built-in font scale, contrast, and WCAG 2.2 AAA controls.',
    'icon'             => 'bi bi-universal-access',
    'block_class'      => AccessibilityControlsPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\ViewTemplates\\Presentation\\Block\\AccessibilityControlsPluginBlock',
        'App\\Modules\\Admin\\ViewTemplates\\Presentation\\Block\\AccessibilityControlsPluginBlock',
    ],
    'variants'         => ['auto', 'compact_icons', 'expanded_wcag', 'shop_pills'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['theme', 'locale'], 'tags' => []],
    'parameters'       => [
        'mode_toggle_label' => ['uitype' => 1001, 'label' => 'Mode Toggle Label', 'default' => '', 'max_length' => 80],
    ],
];
