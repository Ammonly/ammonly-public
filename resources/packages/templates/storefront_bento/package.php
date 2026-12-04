<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'template_storefront_bento',
    'type' => 'template',
    'label' => 'Ammonly Pulse Bento — Dynamic Modular Storefront',
    'theme_name' => 'storefront_bento',
    'version' => '2.0.0',
    'allowed_profiles' => ['@storefront'],
    'assets' => [
        'css' => ['shop.min.css'],
        'js' => ['ammonly-core.min.js'],
    ],
    'regions' => [
        'head-scripts',
        'body-start',
        'customtop',
        'topbar',
        'below-top',
        'brand',
        'menu',
        'search',
        'status',
        'announcement-bar',
        'topbar-end',
        'banner',
        'hero-banner',
        'top-a',
        'top-b',
        'home-top',
        'home-bottom',
        'breadcrumbs',
        'sidebar-left',
        'sidebar-right',
        'main-top',
        'content-top',
        'content-main',
        'content-bottom',
        'main-bottom',
        'bottom-a',
        'bottom-b',
        'product-below-buybox',
        'product-bottom',
        'cart-top',
        'checkout-top',
        'checkout-trust-badges',
        'order-confirmation-bottom',
        'login',
        'login-showcase',
        'footer-about',
        'footer-col-1',
        'footer-col-2',
        'footer-col-3',
        'footer-col-4',
        'footer',
        'footer-bottom',
        'debug',
    ],
    'view_templates' => [
        [
            'id' => 31,
            'code' => 'shop_theme_pulse_bento',
            'name' => 'Pulse Bento — Modular Tile Commerce',
            'view_type' => 'storefront_theme',
            'target_scope' => 'shop',
            'layout_mode' => 'full_width',
            'header_variant' => 'floating_pill',
            'container_width' => 'container-xl',
            'color_primary' => '#047857',
            'color_accent' => '#10b981',
            'font_family' => 'display',
            'twig_template' => 'shop/layout.twig',
            'style_config_json' => '{"preset":"pulse-bento","theme_mode":"light","container_size":"wide",'
                . '"header_variant":"floating_pill","hero_variant":"bento_mosaic","card_variant":"bento_tile",'
                . '"footer_variant":"bento_grid","default_chrome":"bento_tile","font_heading":"display",'
                . '"font_body":"display","radius_scale":"rounded","density":"comfortable","button_style":"pill",'
                . '"show_topbar":true,"show_header":true,"show_breadcrumbs":true,"show_stepper":true,'
                . '"show_free_shipping_bar":true,"show_trust_badges":true,"show_footer":true}',
            'widgets_enabled' => 1,
            'wysiwyg_html' => '<div class="tpl-zone tpl-zone--topbar">{{ zone.announcement_bar }}</div>'
                . '<header class="tpl-zone tpl-zone--island-header">{{ zone.floating_pill_header }}</header>'
                . '<main class="tpl-zone tpl-zone--bento-grid">{{ zone.storefront_content }}</main>'
                . '<footer class="tpl-zone tpl-zone--bento-footer">{{ zone.storefront_footer }}</footer>',
            'layout_json' => '{"zones":["announcement-bar","header","hero-banner","home-top","content-top",'
                . '"content-bottom","footer-about","footer-bottom"]}',
            'description' => 'High-conversion modular Bento storefront with floating island pill navbar, 1:1 inset '
                . 'product tiles, asymmetric category mosaic, crisp studio mint/emerald accents, and dark mode.',
            'is_default' => 0,
            'is_active' => 1,
        ],
    ],
];
