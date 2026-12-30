<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Forms\CmsForm\Presentation\Block\CmsFormPluginBlock;

return [
    'key'              => 'cms_form',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Forms',
    'plugin_type'      => 'form',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Declarative CMS Form Bridge',
    'summary'          => 'Embeds any declarative CMS Form page (lead, contact, ticket, inquiry) as a card or modal.',
    'icon'             => 'bi bi-ui-checks-grid',
    'block_class'      => CmsFormPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Forms\\Presentation\\Block\\CmsFormPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\CmsFormPluginBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => CmsFormPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/cms-pages',
    'source_label'     => 'Manage Pages',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'slug'          => ['uitype' => 1001, 'label' => 'CMS Form Page Slug', 'default' => '', 'max_length' => 160],
        'page_id'       => ['uitype' => 2001, 'label' => 'CMS Form Page ID', 'default' => 0, 'min' => 0],
        'show_trigger'  => ['uitype' => 5001, 'label' => 'Show Modal Trigger Button', 'default' => 0],
        'trigger_label' => ['uitype' => 1001, 'label' => 'Modal Trigger Label', 'default' => '', 'max_length' => 120],
    ],
];
