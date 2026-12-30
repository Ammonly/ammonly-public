<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Forms\B2bLeadModal\Presentation\Block\B2bLeadModalPluginBlock;

return [
    'key'              => 'b2b_lead_modal',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Forms',
    'plugin_type'      => 'form',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'B2B Lead & Partner Modal',
    'summary'          => 'Modal B2B lead and partner inquiry dialog triggered by #lead-modal CTAs.',
    'icon'             => 'bi bi-person-plus',
    'block_class'      => B2bLeadModalPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Forms\\Presentation\\Block\\B2bLeadModalPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\B2bLeadModalPluginBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => B2bLeadModalPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/cms-pages',
    'source_label'     => 'Manage Pages',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'form_key' => [
            'uitype' => 1001, 'label' => 'Form Key', 'default' => 'partner_application', 'max_length' => 64,
        ],
        'lead_type' => [
            'uitype' => 6001, 'label' => 'Lead Type', 'default' => 'partner',
            'options' => ['partner', 'company'],
        ],
        'campaign_public_name' => [
            'uitype' => 1001, 'label' => 'Newsletter Campaign Name (Optional)', 'default' => '', 'max_length' => 120,
        ],
        'show_message'    => ['uitype' => 5001, 'label' => 'Show Notes Textarea', 'default' => 1],
        'show_newsletter' => ['uitype' => 5001, 'label' => 'Show Optional Newsletter Opt-In', 'default' => 0],
        'show_trigger'    => ['uitype' => 5001, 'label' => 'Show Inline Trigger Button', 'default' => 0],
    ],
];
