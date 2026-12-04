<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'template_storefront_atelier',
    'type' => 'template',
    'label' => 'Ammonly Atelier Editorial — Luxury & Minimal Storefront',
    'theme_name' => 'storefront_atelier',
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
            'id' => 30,
            'code' => 'shop_theme_atelier_editorial',
            'name' => 'Atelier Editorial — Minimal Lookbook Commerce',
            'view_type' => 'storefront_theme',
            'target_scope' => 'shop',
            'layout_mode' => 'full_width',
            'header_variant' => 'editorial_split',
            'container_width' => 'container-xl',
            'color_primary' => '#9a5b32',
            'color_accent' => '#c27d4f',
            'font_family' => 'serif',
            'twig_template' => 'shop/layout.twig',
            'style_config_json' => '{"preset":"atelier-editorial","theme_mode":"light",'
                . '"container_size":"standard","header_variant":"editorial_split",'
                . '"hero_variant":"editorial_lookbook","card_variant":"minimal_gallery",'
                . '"footer_variant":"editorial_minimal","default_chrome":"editorial_box",'
                . '"font_heading":"serif","font_body":"sans","radius_scale":"sharp",'
                . '"density":"spacious","button_style":"outline","show_topbar":true,"show_header":true,'
                . '"show_breadcrumbs":true,"show_stepper":true,"show_free_shipping_bar":true,'
                . '"show_trust_badges":true,"show_footer":true}',
            'widgets_enabled' => 1,
            'wysiwyg_html' => '<div class="tpl-zone tpl-zone--topbar">{{ zone.announcement_bar }}</div>'
                . '<header class="tpl-zone tpl-zone--editorial-header">{{ zone.editorial_split_header }}</header>'
                . '<main class="tpl-zone tpl-zone--lookbook">{{ zone.storefront_content }}</main>'
                . '<footer class="tpl-zone tpl-zone--editorial-footer">{{ zone.storefront_footer }}</footer>',
            'layout_json' => '{"zones":["announcement-bar","header","hero-banner","home-top","content-top",'
                . '"content-bottom","footer-about","footer-bottom"]}',
            'description' => 'Refined editorial storefront inspired by luxury D2C houses: warm alabaster & obsidian '
                . 'surfaces, serif display typography, 2-tier split header, architectural 2px borders, and 3:4 cards.',
            'is_default' => 0,
            'is_active' => 1,
        ],
    ],
];
