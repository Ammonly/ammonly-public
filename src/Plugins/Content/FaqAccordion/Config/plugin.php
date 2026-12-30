<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\FaqAccordion\Presentation\Block\FaqAccordionWidgetBlock;

return [
    'key'              => 'faq_accordion',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'structured_params',
    'label'            => 'FAQ Accordion',
    'summary'          => 'Native accessible FAQ accordion built with expandable disclosure panels.',
    'icon'             => 'bi bi-question-circle',
    'block_class'      => FaqAccordionWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\FaqAccordionWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\FaqAccordionWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => FaqAccordionWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'eyebrow'    => ['uitype' => 1001, 'label' => 'Eyebrow Label', 'default' => '', 'max_length' => 80],
        'open_first' => ['uitype' => 5001, 'label' => 'Open First Item By Default', 'default' => 0],
    ],
];
