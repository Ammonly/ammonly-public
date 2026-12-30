<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\Testimonials\Presentation\Block\TestimonialsWidgetBlock;

return [
    'key'              => 'testimonials',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'structured_params',
    'label'            => 'Customer Testimonials & Reviews',
    'summary'          => 'Accessible customer reviews & testimonials carousel or grid with star ratings.',
    'icon'             => 'bi bi-chat-quote',
    'block_class'      => TestimonialsWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\TestimonialsWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\TestimonialsWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => TestimonialsWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'eyebrow' => ['uitype' => 1001, 'label' => 'Eyebrow Label', 'default' => '', 'max_length' => 80],
    ],
];
