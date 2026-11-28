<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$wcagParamsSchema = '[{"name":"sticky_header","type":"boolean","label":"Sticky Header","default":true},'
    . '{"name":"fluid_container","type":"boolean","label":"Fluid Full-Width Container","default":true},'
    . '{"name":"show_breadcrumbs","type":"boolean","label":"Show Breadcrumbs","default":true},'
    . '{"name":"theme_mode","type":"select","label":"High-Contrast Polarity",'
    . '"options":[["light","High-Contrast Daylight"],["dark","High-Contrast Night"]],"default":"light"}]';

return [
    'name' => 'layout_wcag',
    'type' => 'template',
    'label' => 'WCAG 2.2 AAA High-Contrast Shell',
    'theme_name' => 'wcag',
    'version' => '2.0.0',
    'allowed_profiles' => ['panel', 'helpdesk', 'crm'],
    'assets' => [
        'css' => ['tabler.min.css', 'ammonly.min.css'],
        'js' => ['tabler.min.js', 'ammonly-core.min.js'],
    ],
    'regions' => [
        'customtop',
        'topbar',
        'below-top',
        'brand',
        'menu',
        'search',
        'status',
        'toolbar',
        'title',
        'sidebar-left',
        'sidebar-right',
        'sidebar-bottom',
        'breadcrumbs',
        'main-top',
        'top',
        'cpanel',
        'content-main',
        'main-bottom',
        'bottom',
        'mobile-header',
        'mobile-nav',
        'login',
        'footer',
        'debug',
    ],
    'view_templates' => [
        [
            'id' => 101,
            'code' => 'wcag',
            'name' => 'WCAG 2.2 AAA — High-Contrast Accessible Shell',
            'view_type' => 'tier_shell',
            'target_scope' => 'universal',
            'layout_mode' => 'sidebar_left',
            'header_variant' => 'sticky',
            'container_width' => 'container-fluid',
            'color_primary' => '#003399',
            'font_family' => 'sans',
            'sticky_header' => 1,
            'fluid_container' => 1,
            'twig_template' => 'layouts/admin_main.twig',
            'login_twig_template' => 'layouts/guest_auth.twig',
            'component_twig_template' => 'layouts/popup_window.twig',
            'error_twig_template' => 'layouts/error.twig',
            'style_config_json' => '{"theme_mode":"light","container_size":"container-fluid",'
                . '"sticky_header":true,"fluid_container":true,"show_breadcrumbs":true,"high_contrast":true}',
            'params_schema_json' => $wcagParamsSchema,
            'widgets_enabled' => 1,
            'layout_json' => '{"zones":["topbar","brand","menu","search","status","sidebar-left",'
                . '"sidebar-bottom","breadcrumbs","main-top","content-main","main-bottom","login","footer","debug"]}',
            'description' => 'WCAG 2.2 AAA high-contrast accessible shell sharing canonical Joomla 6 positions '
                . 'with distraction-free centered guest authentication.',
            'is_default' => 0,
            'is_active' => 1,
        ],
    ],
];
