<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Auth\CmsAccountMenu\Presentation\Block\CmsAccountMenuPluginBlock;

return [
    'key'              => 'account_menu',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Auth',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Customer Account Menu',
    'summary'          => 'Built-in customer account launcher and sign-in menu.',
    'icon'             => 'bi bi-person-circle',
    'block_class'      => CmsAccountMenuPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\CmsAccountMenuPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\CmsAccountMenuPluginBlock',
    ],
    'variants'         => ['default', 'icon_only'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'show_account' => ['uitype' => 5001, 'label' => 'Show Account Menu', 'default' => true],
    ],
];
