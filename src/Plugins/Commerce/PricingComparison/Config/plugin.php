<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\PricingComparison\Presentation\Block\PricingComparisonWidgetBlock;

return [
    'key'              => 'pricing_comparison',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'structured_params',
    'label'            => 'Pricing & Plan Comparison Matrix',
    'summary'          => 'Configurable plan & license comparison matrix synced with Net/Gross and store currencies.',
    'icon'             => 'bi bi-table',
    'block_class'      => PricingComparisonWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\PricingComparisonWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\PricingComparisonWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => PricingComparisonWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'subtitle'       => ['uitype' => 1001, 'label' => 'Subtitle Copy', 'default' => '', 'max_length' => 255],
        'billing_period' => ['uitype' => 1001, 'label' => 'Billing Period Label', 'default' => '', 'max_length' => 60],
        'tax_rate'       => ['uitype' => 2002, 'label' => 'Tax Rate (%)', 'default' => 0, 'min' => 0, 'max' => 100],
    ],
];
