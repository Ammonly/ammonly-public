-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/LayoutWidgets - Canonical Schema (Module 1081)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_core_layout_widgets` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `widget_key` VARCHAR(64) NOT NULL,
    `owner_module_id` INT UNSIGNED DEFAULT NULL COMMENT 'Owning domain module ID',
    `plugin_type` VARCHAR(32) NOT NULL DEFAULT 'layout_block'
        COMMENT 'layout_block, auth, shell, navigation, commerce, content_plugin, seo',
    `widget_type` VARCHAR(64) NOT NULL DEFAULT 'custom_html',
    `title` VARCHAR(255) NOT NULL,
    `show_title` TINYINT(1) NOT NULL DEFAULT 1,
    `module_tag` VARCHAR(16) NOT NULL DEFAULT 'div' COMMENT 'div, nav, aside, section, header, footer',
    `heading_tag` VARCHAR(16) NOT NULL DEFAULT 'h3' COMMENT 'h1, h2, h3, h4, h5, h6, div',
    `header_class` VARCHAR(128) DEFAULT NULL,
    `position_code` VARCHAR(64) NOT NULL,
    `theme_name` VARCHAR(64) NOT NULL DEFAULT '*',
    `display_variant` VARCHAR(32) NOT NULL DEFAULT 'default'
        COMMENT 'default, pill, icon_only, compact, card, vertical_sidebar, horizontal_navbar, footer_links',
    `chrome` VARCHAR(32) NOT NULL DEFAULT 'inherited'
        COMMENT 'inherited, none, noCard, card, html5, bordered, hero, well',
    `css_classes` VARCHAR(255) DEFAULT NULL,
    `block_class` VARCHAR(255) NOT NULL
        DEFAULT 'App\\Plugins\\Content\\CustomHtml\\Presentation\\Block\\CustomHtmlWidgetBlock',
    `content_html` LONGTEXT DEFAULT NULL,
    `params_json` LONGTEXT DEFAULT NULL,
    `config_json` LONGTEXT DEFAULT NULL,
    `language_code` VARCHAR(12) NOT NULL DEFAULT '*',
    `association_key` VARCHAR(64) DEFAULT NULL COMMENT 'Multilingual widget association key',
    `view_access` VARCHAR(255) NOT NULL DEFAULT 'guest',
    `allowed_profile_ids` JSON DEFAULT NULL,
    `allowed_access_ids` JSON DEFAULT NULL,
    `menu_assignment` VARCHAR(32) NOT NULL DEFAULT 'all' COMMENT 'all, selected, except',
    `assigned_menu_ids` VARCHAR(255) DEFAULT NULL COMMENT 'CSV of menu item IDs',
    `publish_up` DATETIME DEFAULT NULL,
    `publish_down` DATETIME DEFAULT NULL,
    `sort_order` INT NOT NULL DEFAULT 1,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `origin`         VARCHAR(16) NOT NULL DEFAULT 'core' COMMENT 'Catalog row origin',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `owner` INT DEFAULT 1,
    `created_by` INT DEFAULT 1,
    `updated_by` INT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY `idx_widget_key` (`widget_key`),
    KEY `idx_widget_access_pos_lang` (`special_access`, `position_code`, `language_code`, `sort_order`),
    KEY `idx_widget_pos_theme` (`position_code`, `theme_name`, `special_access`, `sort_order`),
    KEY `idx_widget_owner_mod` (`owner_module_id`, `special_access`),
    KEY `idx_t1_core_layout_widgets_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `t2_core_layout_widgets` LIKE `t1_core_layout_widgets`;
CREATE TABLE IF NOT EXISTS `t3_core_layout_widgets` LIKE `t1_core_layout_widgets`;
