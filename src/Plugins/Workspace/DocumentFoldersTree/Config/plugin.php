<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Workspace\DocumentFoldersTree\Presentation\Block\DocumentFoldersTreePluginBlock;

return [
    'key'              => 'document_folders_tree',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['workspace'],
    'group'            => 'Workspace',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Document Folders Tree',
    'summary'          => 'Hierarchical Document Folders explorer (sidebar-right / workspace-left).',
    'icon'             => 'bi bi-folder2-open',
    'block_class'      => DocumentFoldersTreePluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Desk\\Documents\\Presentation\\Block\\DocumentFoldersTreePluginBlock',
        'App\\Modules\\Documents\\Presentation\\Block\\DocumentFoldersTreePluginBlock',
    ],
    'variants'         => ['default', 'compact', 'wcag'],
    'default_chrome'   => 'raw',
    'source_url'       => '/documents',
    'source_label'     => 'Open Documents',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [],
];
