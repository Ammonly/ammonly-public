-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Menu - Sections & Field Definitions for Module 2 (system_menu)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(201, 2, 'basic', 'Details & Destination', 'bi bi-menu-button-wide', 10, 1, 1, 1, 1, 1),
(205, 2, 'link_type', 'Link Type & Appearance', 'bi bi-link-45deg', 15, 0, 1, 1, 1, 1),
(202, 2, 'display', 'Page Display', 'bi bi-layout-text-window-reverse', 20, 0, 1, 1, 1, 1),
(203, 2, 'seo', 'Metadata & Language', 'bi bi-search', 30, 0, 1, 1, 1, 1),
(204, 2, 'system', 'Access & System Info', 'bi bi-gear', 40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
-- Section 201: Details & Destination
(2, 'label', 'mn.label', 'Menu Label', 1001, 1, 1, 1, 0, 0, 0, 10, 201, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. Customers, About Us, Product Catalog', 1, 1),
(2, 'target_tier_id', 'mn.target_tier_id', 'System Tier / Portal', 7001, 1, 1, 1, 0, 0, 0, 15, 201, NULL,
 'tiers', 'p_core_tiers', 'id', 'name', NULL, NULL, NULL, '1', NULL, 1, 1),
(2, 'menu_location', 'mn.menu_location', 'Menu Location', 6001, 1, 1, 0, 0, 0, 0, 20, 201, 1283, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 'sidebar_main', NULL, 1, 1),
(2, 'parent_id', 'mn.parent_id', 'Parent Menu Item', 7001, 1, 1, 0, 0, 0, 0, 25, 201, NULL,
 'system_menu', 'p_core_menu_records', 'id', 'label', NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'type', 'mn.type', 'Node Type', 6001, 1, 1, 1, 0, 0, 0, 30, 201, 4, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 'view', NULL, 1, 1),
(2, 'target_type', 'mn.target_type', 'Target View Type', 6001, 1, 1, 0, 0, 0, 0, 40, 201, 1281, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 'module_view', NULL, 1, 1),
(2, 'module_name', 'mn.module_name', 'CRUD / System Module', 7001, 1, 1, 0, 0, 0, 0, 42, 201, NULL,
 'modules', 'p_core_module_records', 'name', 'label', NULL, NULL, NULL, NULL, 'Select module for CRUD/Tree view', 1, 1),
(2, 'target_entity_id', 'mn.target_entity_id', 'Target Record (Article / Category / Product)',
 2001, 1, 1, 0, 0, 0, 0, 44, 201, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'Select or enter target record ID', 1, 1),
(2, 'route_url', 'mn.route_url', 'Route URL', 1001, 1, 1, 0, 0, 0, 0, 50, 201, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'Auto-generated from module/article or custom URL', 1, 1),
(2, 'sort_order', 'mn.sort_order', 'Sort Order', 2001, 1, 0, 1, 0, 0, 0, 60, 201, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '10', NULL, 1, 1),
(2, 'is_active', 'mn.is_active', 'Active', 5001, 1, 1, 0, 0, 0, 0, 65, 201, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1),
(2, 'is_home', 'mn.is_home', 'Default Home Page', 5001, 1, 1, 0, 0, 0, 0, 68, 201, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),

-- Section 205: Link Type & Appearance
(2, 'icon_class', 'mn.icon_class', 'Icon Class', 6002, 0, 0, 0, 0, 0, 0, 10, 205, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'show_in_menu', 'mn.show_in_menu', 'Display in Navigation Bar', 5001, 1, 1, 0, 0, 0, 0, 20, 205, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1),
(2, 'open_in_new_tab', 'mn.open_in_new_tab', 'Open in New Browser Tab', 5001, 1, 1, 0, 0, 0, 0, 30, 205, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(2, 'template_id', 'mn.template_id', 'View Template (CRUD / CMS / Storefront)', 7001, 1, 1, 0, 0, 0, 0, 40, 205, NULL,
 'view_templates', 'p_core_view_template_records', 'id', 'name', NULL, NULL, NULL, '1', NULL, 1, 1),
(2, 'storefront_theme_id', 'mn.storefront_theme_id', 'Storefront Master Theme Override',
 7001, 1, 1, 0, 0, 0, 0, 50, 205, NULL,
 'view_templates', 'p_core_view_template_records', 'id', 'name', NULL, NULL,
 '{"view_type":"storefront_theme"}', NULL, 'Inherit default Storefront Master Theme', 1, 1),

-- Section 202: Page Display
(2, 'page_heading', 'mn.page_heading', 'Custom Page Heading (H1 Override)', 1001, 0, 1, 0, 0, 0, 0, 70, 202, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Optional full page heading different from menu label', 1, 1),
(2, 'show_page_heading', 'mn.show_page_heading', 'Show Page Heading Banner', 5001, 1, 1, 0, 0, 0, 0, 72, 202, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1),
(2, 'page_heading_tag', 'mn.page_heading_tag', 'Page Heading HTML Tag', 6001, 1, 1, 0, 0, 0, 0, 74, 202, 1284,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'h1', NULL, 1, 1),
(2, 'sidebar_position', 'mn.sidebar_position', 'Sidebar / Menu Position Override', 6001, 1, 1, 0, 0, 0, 0, 76, 202,
 1288, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'default', NULL, 1, 1),
(2, 'sort_mode', 'mn.sort_mode', 'Content Ordering Override', 6001, 1, 1, 0, 0, 0, 0, 78, 202, 1282, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 'use_default', NULL, 1, 1),

-- Section 203: Metadata & Language
(2, 'meta_title', 'mn.meta_title', 'SEO Title Override (Browser Title)', 1001, 1, 1, 0, 0, 0, 0, 90, 203, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Optimal length: 50-60 characters', 1, 1),
(2, 'meta_description', 'mn.meta_description', 'SEO Meta Description Override', 1002, 0, 0, 0, 0, 0, 0, 92, 203, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Optimal length: 120-160 characters', 1, 1),
(2, 'meta_robots', 'mn.meta_robots', 'Robots Directive Override', 6001, 1, 1, 0, 0, 0, 0, 94, 203, 1289, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 'index, follow', NULL, 1, 1),
(2, 'language_code', 'mn.language_code', 'Language', 6001, 1, 1, 0, 0, 0, 0, 96, 203, 1293, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, '*', NULL, 1, 1),
(2, 'association_key', 'mn.association_key', 'Translation Group Key', 1001, 1, 1, 0, 0, 0, 0, 98, 203, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'e.g. assoc_menu_about', 1, 1),

-- Section 204: Access & System Info
(2, 'view_access', 'mn.view_access', 'Visibility Access', 6015, 1, 1, 0, 0, 0, 0, 100, 204, 1280, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, 'guest', NULL, 1, 1),
(2, 'allowed_profile_ids', 'mn.allowed_profile_ids', 'Allowed Permission Profiles',
 7005, 0, 1, 0, 0, 0, 0, 101, 204, NULL,
 'system_profiles', 'p_mod_profiles_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'allowed_access_ids', 'mn.allowed_access_ids', 'Allowed Access Policies',
 7005, 0, 1, 0, 0, 0, 0, 102, 204, NULL,
 'system_access', 'p_mod_access_records', 'id', 'name', NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'id', 'mn.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 105, 204, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'path', 'mn.path', 'Tree Path', 1001, 1, 1, 0, 0, 1, 1, 108, 204, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'created_by', 'mn.created_by', 'Created By', 7004, 1, 1, 0, 0, 1, 1, 110, 204, NULL,
 'users', 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'owner', 'mn.owner', 'Owner', 7004, 1, 1, 0, 0, 0, 0, 112, 204, NULL,
 'users', 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'co_owners', 'mn.co_owners', 'Co-owners', 7005, 0, 1, 0, 0, 0, 0, 115, 204, NULL,
 'users', 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'created_at', 'mn.created_at', 'Created At', 4002, 1, 1, 0, 0, 1, 1, 120, 204, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'updated_at', 'mn.updated_at', 'Updated At', 4002, 1, 1, 1, 0, 1, 1, 125, 204, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1),
(2, 'special_access', 'mn.special_access', 'Access', 6010, 1, 1, 0, 0, 1, 1, 960, 204, 80, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, '1', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `uitype_id` = VALUES(`uitype_id`),
    `section_id` = VALUES(`section_id`),
    `picklist_id` = VALUES(`picklist_id`),
    `relation_module` = VALUES(`relation_module`),
    `relation_table` = VALUES(`relation_table`),
    `relation_key` = VALUES(`relation_key`),
    `relation_label` = VALUES(`relation_label`),
    `filter_options` = VALUES(`filter_options`),
    `default_value` = VALUES(`default_value`),
    `placeholder` = VALUES(`placeholder`),
    `sort_order` = VALUES(`sort_order`);
