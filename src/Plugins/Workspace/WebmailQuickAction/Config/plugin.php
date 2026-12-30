<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Workspace\WebmailQuickAction\Presentation\Block\WebmailQuickActionPluginBlock;

return [
    'key'              => 'quick_webmail',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['workspace'],
    'group'            => 'Workspace',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Webmail Quick Action',
    'summary'          => 'Topbar shortcut button to the Webmail inbox when Webmail is enabled.',
    'icon'             => 'bi bi-envelope',
    'block_class'      => WebmailQuickActionPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Desk\\Webmail\\Presentation\\Block\\WebmailQuickActionPluginBlock',
        'App\\Modules\\User\\Webmail\\Presentation\\Block\\WebmailQuickActionPluginBlock',
    ],
    'variants'         => ['default', 'labeled'],
    'default_chrome'   => 'raw',
    'source_url'       => '/mail',
    'source_label'     => 'Open Webmail',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Button Label Override', 'default' => '', 'max_length' => 64],
    ],
];
