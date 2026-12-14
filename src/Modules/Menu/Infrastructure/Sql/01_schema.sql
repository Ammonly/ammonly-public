-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Menu - Schema (Part 1)
-- Physical Multi-Tier Navigation Menu Tables Isolated Per Tier
-- ============================================================================

-- Table 1: p_core_menu_records (Panel Tier 1 Navigation Menu Table)
CREATE TABLE IF NOT EXISTS `p_core_menu_records` (
  `id`                int(10) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id`         int(10) unsigned DEFAULT NULL,
  `level`             int(10) unsigned NOT NULL DEFAULT 1,
  `lft`               int(11) NOT NULL DEFAULT 0,
  `rgt`               int(11) NOT NULL DEFAULT 0,
  `path`              varchar(512) DEFAULT NULL,
  `target_tier_id`    tinyint(3) unsigned NOT NULL DEFAULT 1,
  `menu_location`     varchar(64) NOT NULL DEFAULT 'sidebar_main'
    COMMENT 'sidebar_main, storefront_header, storefront_footer, storefront_user, quick_menu',
  `language_code`     varchar(12) NOT NULL DEFAULT '*' COMMENT '*, pl, en, de',
  `association_key`   varchar(64) DEFAULT NULL COMMENT 'Shared translation association key',
  `is_home`           tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = Default home page for tier/language',
  `view_access`       varchar(255) NOT NULL DEFAULT 'guest' COMMENT 'Multi-value visibility levels (Picklist 1280)',
  `allowed_profile_ids` JSON DEFAULT NULL COMMENT 'Optional multi-profile visibility scope (#83)',
  `allowed_access_ids`  JSON DEFAULT NULL COMMENT 'Optional multi-access policy visibility scope (#84)',
  `sort_mode`         varchar(32) NOT NULL DEFAULT 'use_default'
    COMMENT 'use_default, manual_order, featured_order, publish_desc, title_asc, hits_desc, price_asc, price_desc',
  `module_name`       varchar(64) DEFAULT NULL,
  `name`              varchar(128) NOT NULL DEFAULT '',
  `type`              varchar(32) NOT NULL DEFAULT 'view',
  `target_type`       varchar(32) NOT NULL DEFAULT 'module_view'
    COMMENT 'module_view, single_article, landing_page, category_*, featured_*, tagged_items, contact_*, shop_*',
  `target_entity_id`  int(10) unsigned DEFAULT NULL,
  `template_id`       int(10) unsigned DEFAULT 1,
  `storefront_theme_id` int(10) unsigned DEFAULT NULL
    COMMENT 'Optional master storefront_theme override inherited by child items',
  `sidebar_position`  varchar(16) NOT NULL DEFAULT 'default' COMMENT 'default, left, right, both, none',
  `page_heading`      varchar(255) DEFAULT NULL,
  `show_page_heading` tinyint(1) NOT NULL DEFAULT 0,
  `page_heading_tag`  varchar(16) NOT NULL DEFAULT 'h1' COMMENT 'h1, h2, h3, div, hidden',
  `show_in_menu`      tinyint(1) NOT NULL DEFAULT 1,
  `open_in_new_tab`   tinyint(1) NOT NULL DEFAULT 0,
  `meta_title`        varchar(255) DEFAULT NULL,
  `meta_description`  text DEFAULT NULL,
  `meta_robots`       varchar(64) NOT NULL DEFAULT 'index, follow',
  `label`             varchar(128) NOT NULL,
  `route_url`         varchar(255) DEFAULT NULL,
  `icon_class`        varchar(64) DEFAULT NULL,
  `params_json`       longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`params_json`)),
  `sort_order`        int(11) NOT NULL DEFAULT 0,
  `is_active`         tinyint(1) NOT NULL DEFAULT 1,
  `status`            varchar(32) NOT NULL DEFAULT 'active',
  `description`       text DEFAULT NULL,
  `special_access`    tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`        datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at`        datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by`        int(10) unsigned NOT NULL DEFAULT 1,
  `owner`             int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_p_menu_parent` (`parent_id`),
  KEY `idx_p_menu_nested` (`target_tier_id`, `lft`, `rgt`),
  KEY `idx_p_menu_location_lang` (`target_tier_id`, `menu_location`, `language_code`, `is_active`),
  KEY `idx_p_menu_assoc` (`association_key`),
  KEY `idx_p_menu_home` (`target_tier_id`, `is_home`, `language_code`),
  KEY `idx_p_menu_path` (`path`(191)),
  KEY `idx_p_menu_target_tier` (`target_tier_id`),
  KEY `idx_p_menu_tier_parent_sort` (`target_tier_id`, `parent_id`, `sort_order`),
  KEY `idx_p_menu_module` (`module_name`),
  KEY `idx_p_menu_template` (`template_id`),
  KEY `idx_p_menu_sf_theme` (`storefront_theme_id`),
  KEY `idx_p_menu_sort` (`sort_order`),
  KEY `idx_p_menu_active` (`is_active`),
  KEY `idx_p_core_menu_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table 2: h_core_menu_records (Helpdesk Tier 2 Navigation Menu Table)
CREATE TABLE IF NOT EXISTS `h_core_menu_records` LIKE `p_core_menu_records`;

-- Table 3: c_core_menu_records (CRM Tier 3 Navigation Menu Table)
CREATE TABLE IF NOT EXISTS `c_core_menu_records` LIKE `p_core_menu_records`;

-- Table 4: s_core_menu_records (Shop Tier 4 Navigation Menu Table)
CREATE TABLE IF NOT EXISTS `s_core_menu_records` LIKE `p_core_menu_records`;
