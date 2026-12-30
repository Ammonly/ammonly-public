<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\WorkspaceBreadcrumbs\Presentation\Block\WorkspaceBreadcrumbsPluginBlock;

return [
    'key'              => 'breadcrumbs',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Workspace Breadcrumbs & View Switcher',
    'summary'          => 'Universal workspace breadcrumbs trail and view mode switcher.',
    'icon'             => 'bi bi-signpost-split',
    'block_class'      => WorkspaceBreadcrumbsPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\ViewTemplates\\Presentation\\Block\\WorkspaceBreadcrumbsPluginBlock',
        'App\\Modules\\Admin\\ViewTemplates\\Presentation\\Block\\WorkspaceBreadcrumbsPluginBlock',
    ],
    'variants'         => WorkspaceBreadcrumbsPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'suppress_breadcrumbs' => ['uitype' => 5001, 'label' => 'Suppress Breadcrumbs', 'default' => false],
    ],
];
