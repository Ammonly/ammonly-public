<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\CmsBreadcrumbs\Presentation\Block\BreadcrumbsPluginBlock;

return [
    'key'              => 'cms_breadcrumbs',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'system_fixed',
    'label'            => 'CMS Page Breadcrumbs',
    'summary'          => 'Storefront and CMS page breadcrumb trail.',
    'icon'             => 'bi bi-signpost-split',
    'block_class'      => BreadcrumbsPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\BreadcrumbsPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\BreadcrumbsPluginBlock',
    ],
    'variants'         => ['standard', 'compact', 'card'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'home_label' => ['uitype' => 1001, 'label' => 'Home Crumb Label', 'default' => 'Store', 'max_length' => 64],
        'home_url'   => ['uitype' => 1007, 'label' => 'Home Crumb URL', 'default' => '/cms'],
    ],
];
