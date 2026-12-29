<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/** @var list<array<string, mixed>> $cmsViewTemplates */
$cmsViewTemplates = require __DIR__ . '/templates_cms.php';

$defaultStyleJson = '{"theme_mode":"dark","container_size":"container-fluid","show_breadcrumbs":true}';
$shellParamsSchema = '[{"name":"sticky_header","type":"boolean","label":"Sticky Header","default":true},'
    . '{"name":"fluid_container","type":"boolean","label":"Fluid Full-Width Container","default":true},'
    . '{"name":"show_breadcrumbs","type":"boolean","label":"Show Breadcrumbs","default":true},'
    . '{"name":"theme_mode","type":"select","label":"Default Color Scheme",'
    . '"options":[["light","Light Mode"],["dark","Dark Mode"]],"default":"light"},'
    . '{"name":"sidebar_style","type":"select","label":"Sidebar Surface Style",'
    . '"options":[["surface","Clean Surface"],["tinted","Tinted Rail"],["dark_rail","Dark Obsidian Rail"]],'
    . '"default":"surface"},'
    . '{"name":"header_style","type":"select","label":"Header Surface Style",'
    . '"options":[["glass","Translucent Glass"],["solid","Solid Surface"],["bordered","Accent Bordered"]],'
    . '"default":"glass"},'
    . '{"name":"corner_style","type":"select","label":"Corner Radius Style",'
    . '"options":[["rounded","Modern Rounded (10px)"],["sharp","Architectural Sharp (4px)"],'
    . '["pill","Soft Pill (16px)"]],"default":"rounded"},'
    . '{"name":"color_primary","type":"color","label":"Primary Brand Color (blank = tier palette)","default":""},'
    . '{"name":"color_header_bg","type":"color","label":"Header Background Color","default":""},'
    . '{"name":"color_sidebar_bg","type":"color","label":"Sidebar Background Color","default":""},'
    . '{"name":"color_body_bg","type":"color","label":"Body Background Color","default":""}]';

return [
    'name' => 'layout_tabler',
    'type' => 'template',
    'label' => 'Tabler Fluid UI Theme',
    'theme_name' => 'tabler',
    'version' => '2.0.0',
    'allowed_profiles' => ['@non_cms'],
    'assets' => [
        'css' => ['tabler.min.css', 'ammonly.min.css'],
        'js' => ['tabler.min.js'],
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
        'login-showcase',
        'footer',
        'debug',
        'auth-main',
        'header-top',
    ],
    'positions' => [
        ['id' => 1, 'theme_name' => 'guest', 'position_code' => 'auth-main', 'display_name' => 'Main Auth Position'],
        [
            'id' => 2,
            'theme_name' => 'authenticated',
            'position_code' => 'header-top',
            'display_name' => 'Top Header Bar',
        ],
        [
            'id' => 3,
            'theme_name' => 'authenticated',
            'position_code' => 'sidebar-left',
            'display_name' => 'Left Sidebar Zone',
        ],
        [
            'id' => 4,
            'theme_name' => 'authenticated',
            'position_code' => 'sidebar-right',
            'display_name' => 'Right Sidebar Zone',
        ],
        [
            'id' => 5,
            'theme_name' => 'authenticated',
            'position_code' => 'content-main',
            'display_name' => 'Main Content Zone',
        ],
        [
            'id' => 6,
            'theme_name' => 'tabler',
            'position_code' => 'auth-main',
            'display_name' => 'Tabler Main Auth Position',
        ],
        [
            'id' => 7,
            'theme_name' => 'tabler',
            'position_code' => 'header-top',
            'display_name' => 'Tabler Top Header Bar',
        ],
        [
            'id' => 8,
            'theme_name' => 'tabler',
            'position_code' => 'sidebar-left',
            'display_name' => 'Tabler Left Sidebar Zone',
        ],
        [
            'id' => 9,
            'theme_name' => 'tabler',
            'position_code' => 'content-main',
            'display_name' => 'Tabler Main Content Zone',
        ],
        ['theme_name' => 'tabler', 'position_code' => 'customtop', 'display_name' => 'Top Announcement Banner'],
        ['theme_name' => 'tabler', 'position_code' => 'topbar', 'display_name' => 'Top Utility Bar'],
        ['theme_name' => 'tabler', 'position_code' => 'below-top', 'display_name' => 'Below Top Bar'],
        ['theme_name' => 'tabler', 'position_code' => 'brand', 'display_name' => 'Brand Identity & Logo'],
        ['theme_name' => 'tabler', 'position_code' => 'menu', 'display_name' => 'Primary Navigation Menu'],
        ['theme_name' => 'tabler', 'position_code' => 'search', 'display_name' => 'Global Search Bar'],
        ['theme_name' => 'tabler', 'position_code' => 'status', 'display_name' => 'Header Status & Quick Actions'],
        ['theme_name' => 'tabler', 'position_code' => 'toolbar', 'display_name' => 'Contextual Action Toolbar'],
        ['theme_name' => 'tabler', 'position_code' => 'title', 'display_name' => 'Page Title Slot'],
        ['theme_name' => 'tabler', 'position_code' => 'sidebar-right', 'display_name' => 'Right Sidebar Zone'],
        ['theme_name' => 'tabler', 'position_code' => 'sidebar-bottom', 'display_name' => 'Sidebar Bottom Zone'],
        ['theme_name' => 'tabler', 'position_code' => 'breadcrumbs', 'display_name' => 'Breadcrumbs Trail'],
        ['theme_name' => 'tabler', 'position_code' => 'main-top', 'display_name' => 'Above Main Content'],
        ['theme_name' => 'tabler', 'position_code' => 'top', 'display_name' => 'Top Content Slot'],
        ['theme_name' => 'tabler', 'position_code' => 'cpanel', 'display_name' => 'Control Panel Widgets'],
        ['theme_name' => 'tabler', 'position_code' => 'main-bottom', 'display_name' => 'Below Main Content'],
        ['theme_name' => 'tabler', 'position_code' => 'bottom', 'display_name' => 'Bottom Content Slot'],
        ['theme_name' => 'tabler', 'position_code' => 'mobile-header', 'display_name' => 'Mobile Header Actions'],
        ['theme_name' => 'tabler', 'position_code' => 'mobile-nav', 'display_name' => 'Mobile Bottom Navigation'],
        ['theme_name' => 'tabler', 'position_code' => 'login', 'display_name' => 'Guest Authentication Card'],
        ['theme_name' => 'tabler', 'position_code' => 'login-showcase', 'display_name' => 'Guest Login Showcase'],
        ['theme_name' => 'tabler', 'position_code' => 'footer', 'display_name' => 'Footer Bar'],
        ['theme_name' => 'tabler', 'position_code' => 'debug', 'display_name' => 'Diagnostics & Companion Modals'],
    ],
    'assignments' => [],
    'view_templates' => [
        [
            'id' => 1,
            'code' => 'universal_crud_list',
            'name' => 'Universal Record List (DataGrid CRUD)',
            'view_type' => 'list',
            'target_scope' => 'universal',
            'layout_mode' => 'full_width',
            'twig_template' => null,
            'style_config_json' => $defaultStyleJson,
            'widgets_enabled' => 1,
            'wysiwyg_html' => '<div class="tpl-zone tpl-zone--breadcrumbs">{{ zone.breadcrumbs }}</div>'
                . '<div class="tpl-zone tpl-zone--filters">{{ zone.filter_tabs }}</div>'
                . '<div class="tpl-zone tpl-zone--datagrid">{{ zone.datagrid_table }}</div>',
            'layout_json' => '{"zones":["breadcrumbs","filter_tabs","toolbar_actions","datagrid_table","pagination"]}',
            'description' => 'Universal tabular DataGrid template supporting filtering, sorting, and bulk actions '
                . 'for CRUD modules.',
            'is_default' => 1,
            'special_access' => 1,
        ],
        [
            'id' => 2,
            'code' => 'universal_record_detail',
            'name' => 'Universal 360° Zoned Record Detail',
            'view_type' => 'detail',
            'target_scope' => 'universal',
            'layout_mode' => 'full_width',
            'twig_template' => null,
            'style_config_json' => $defaultStyleJson,
            'widgets_enabled' => 0,
            'wysiwyg_html' => '<div class="row g-3"><div class="col-lg-3">{{ zone.left_profile }}</div>'
                . '<div class="col-lg-6">{{ zone.center_stream }}</div>'
                . '<div class="col-lg-3">{{ zone.right_relations }}</div></div>',
            'layout_json' => '{"zones":["breadcrumbs","left_profile","center_stream","right_relations"]}',
            'description' => 'Universal 3-column and 2-column zoned 360° record detail workspace with dynamic '
                . 'relation blocks, communication stream, and inline field quick-edit.',
            'is_default' => 1,
            'special_access' => 1,
        ],
        [
            'id' => 3,
            'code' => 'universal_record_form',
            'name' => 'Universal Create & Edit Form',
            'view_type' => 'form',
            'target_scope' => 'universal',
            'layout_mode' => 'full_width',
            'twig_template' => null,
            'style_config_json' => $defaultStyleJson,
            'widgets_enabled' => 0,
            'wysiwyg_html' => '<div class="tpl-zone tpl-zone--form-header">{{ zone.breadcrumbs }}</div>'
                . '<div class="tpl-zone tpl-zone--form-sections">{{ zone.form_sections }}</div>',
            'layout_json' => '{"zones":["breadcrumbs","form_sections","form_actions"]}',
            'description' => 'Universal record creation and editing form template with sections and field validation.',
            'is_default' => 1,
            'special_access' => 1,
        ],
        [
            'id' => 4,
            'code' => 'universal_tree_view',
            'name' => 'Universal Tree View (Hierarchy)',
            'view_type' => 'tree',
            'target_scope' => 'universal',
            'layout_mode' => 'full_width',
            'twig_template' => null,
            'style_config_json' => $defaultStyleJson,
            'widgets_enabled' => 1,
            'wysiwyg_html' => '<div class="tpl-zone tpl-zone--breadcrumbs">{{ zone.breadcrumbs }}</div>'
                . '<div class="tpl-zone tpl-zone--tree-board">{{ zone.tree_manager }}</div>',
            'layout_json' => '{"zones":["breadcrumbs","tree_toolbar","tree_manager"]}',
            'description' => 'Hierarchical template for tree-structured modules (Menu, Organizational Structure, '
                . 'Profiles, Access Rules).',
            'is_default' => 1,
            'special_access' => 1,
        ],
        [
            'id' => 5,
            'code' => 'universal_dashboard_grid',
            'name' => 'Zoned Bento Analytics Dashboard',
            'view_type' => 'dashboard',
            'target_scope' => 'universal',
            'layout_mode' => 'full_width',
            'twig_template' => null,
            'style_config_json' => $defaultStyleJson,
            'widgets_enabled' => 1,
            'wysiwyg_html' => '<div class="tpl-zone tpl-zone--dashboard-header">{{ zone.breadcrumbs }}</div>'
                . '<div class="tpl-zone tpl-zone--bento">{{ zone.dashboard_widgets }}</div>',
            'layout_json' => '{"zones":["breadcrumbs","dashboard_kpi_ribbon","dashboard_tabs","dashboard_bento"]}',
            'description' => 'Zoned Bento CSS Grid analytics dashboard supporting KPI ribbons, '
                . 'charts, lists, and maps.',
            'is_default' => 1,
            'special_access' => 1,
        ],
        [
            'id' => 100,
            'code' => 'tabler',
            'name' => 'Tabler Fluid UI — Default Tier Shell',
            'view_type' => 'tier_shell',
            'target_scope' => 'universal',
            'layout_mode' => 'sidebar_left',
            'header_variant' => 'sticky',
            'container_width' => 'container-fluid',
            'color_primary' => '',
            'font_family' => 'sans',
            'sticky_header' => 1,
            'fluid_container' => 1,
            'twig_template' => 'layouts/admin_main.twig',
            'login_twig_template' => 'layouts/guest_auth.twig',
            'component_twig_template' => 'layouts/popup_window.twig',
            'error_twig_template' => 'layouts/error.twig',
            'style_config_json' => '{"theme_mode":"light","container_size":"container-fluid",'
                . '"sidebar_style":"surface","header_style":"glass","corner_style":"rounded",'
                . '"sticky_header":true,"fluid_container":true,"show_breadcrumbs":true}',
            'params_schema_json' => $shellParamsSchema,
            'widgets_enabled' => 1,
            'layout_json' => '{"zones":["topbar","brand","menu","search","status","sidebar-left",'
                . '"sidebar-bottom","breadcrumbs","main-top","content-main","main-bottom","login",'
                . '"login-showcase","footer","debug"]}',
            'description' => 'Flagship Tabler Fluid UI master shell template supporting canonical layout positions, '
                . 'dedicated guest login view, popup component shell, and light/dark color modes.',
            'is_default' => 1,
            'special_access' => 1,
        ],
        ...$cmsViewTemplates,
    ],
];
