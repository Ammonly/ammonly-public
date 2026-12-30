<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\LanguageSwitcher\Presentation\Block\LanguageSwitcherPluginBlock;

return [
    'key'              => 'language_switcher',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Language Switcher',
    'summary'          => 'Built-in language selector powered by Languages & Translations.',
    'icon'             => 'bi bi-translate',
    'block_class'      => LanguageSwitcherPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Translation\\Presentation\\Block\\LanguageSwitcherPluginBlock',
        'App\\Core\\Content\\Settings\\Presentation\\Block\\LanguageSwitcherWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\LanguageSwitcherWidgetBlock',
        'LanguageSwitcherWidgetBlock',
    ],
    'variants'         => ['auto', 'pill', 'dropdown', 'wcag', 'inline_links'],
    'default_chrome'   => 'raw',
    'source_url'       => '/system/languages',
    'source_label'     => 'Manage Languages',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'theme'], 'tags' => []],
    'parameters'       => [
        'show_lang' => ['uitype' => 5001, 'label' => 'Show Language Switcher', 'default' => true],
    ],
];
