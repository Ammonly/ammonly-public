<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$wcagShopSchema = '[{"name":"theme_mode","type":"select","label":"WCAG Contrast Polarity",'
    . '"options":[["light","Daylight AAA (Cobalt)"],["dark","High-Contrast Night AAA (Yellow)"]],"default":"light"},'
    . '{"name":"sticky_header","type":"boolean","label":"Sticky Header","default":true},'
    . '{"name":"show_topbar","type":"boolean","label":"Show Announcement Bar","default":true},'
    . '{"name":"show_breadcrumbs","type":"boolean","label":"Show Breadcrumbs","default":true}]';

return [
    'name' => 'template_storefront_wcag',
    'type' => 'template',
    'label' => 'Ammonly Storefront WCAG 2.2 AAA — Accessible Commerce',
    'theme_name' => 'wcag',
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
        'banner',
        'hero-banner',
        'top-a',
        'top-b',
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
        'login',
        'login-showcase',
        'footer-about',
        'footer-col-1',
        'footer-col-2',
        'footer-col-3',
        'footer-col-4',
        'footer',
        'footer-bottom',
        'announcement-bar',
        'topbar-start',
        'topbar-end',
        'debug',
    ],
    'view_templates' => [
        [
            'id' => 32,
            'code' => 'shop_theme_wcag_aaa',
            'name' => 'WCAG 2.2 AAA — High-Contrast Accessible Storefront',
            'view_type' => 'storefront_theme',
            'target_scope' => 'shop',
            'layout_mode' => 'full_width',
            'header_variant' => 'sticky',
            'container_width' => 'container-xl',
            'color_primary' => '#003399',
            'color_accent' => '#0055cc',
            'font_family' => 'sans',
            'sticky_header' => 1,
            'fluid_container' => 0,
            'twig_template' => 'shop/layout.twig',
            'login_twig_template' => 'shop/account/login.twig',
            'error_twig_template' => 'shop/404.twig',
            'style_config_json' => '{"preset":"wcag-aaa","theme_mode":"light","container_size":"standard",'
                . '"header_variant":"sticky","hero_variant":"wcag_clean","card_variant":"wcag_accessible",'
                . '"footer_variant":"wcag_structured","default_chrome":"wcag_frame","font_heading":"sans",'
                . '"font_body":"sans","radius_scale":"sharp","density":"comfortable","button_style":"solid",'
                . '"high_contrast":true,"show_topbar":true,"show_header":true,"show_breadcrumbs":true,'
                . '"show_stepper":true,"show_footer":true}',
            'params_schema_json' => $wcagShopSchema,
            'widgets_enabled' => 1,
            'layout_json' => '{"zones":["topbar","brand","menu","search","status","banner","top-a","top-b",'
                . '"breadcrumbs","main-top","content-main","main-bottom","bottom-a","bottom-b","footer"]}',
            'description' => 'WCAG 2.2 AAA architectural high-contrast storefront with 2px solid borders, '
                . 'strict >= 7:1 contrast tokens, zero shadows, and canonical layout slot positions.',
            'is_default' => 0,
            'is_active' => 1,
        ],
    ],
];
