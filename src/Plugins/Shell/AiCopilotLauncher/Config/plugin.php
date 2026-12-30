<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\AiCopilotLauncher\Presentation\Block\AiCopilotLauncherPluginBlock;

return [
    'key'              => 'ai_copilot_launcher',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'AI Copilot Assistant Launcher',
    'summary'          => 'Authenticated AI Copilot assistant drawer trigger gated by active AI integrations and CBAC.',
    'icon'             => 'bi bi-stars',
    'block_class'      => AiCopilotLauncherPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Assistant\\Presentation\\Block\\AiCopilotLauncherPluginBlock',
    ],
    'variants'         => ['default', 'compact', 'pill'],
    'default_chrome'   => 'raw',
    'source_url'       => '/automation/integrations',
    'source_label'     => 'Manage AI Integrations',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Button Label Override', 'default' => '', 'max_length' => 64],
    ],
];
