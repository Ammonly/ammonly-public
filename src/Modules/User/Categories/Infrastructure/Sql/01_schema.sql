-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Categories - Multi-Tier Schema (p_, h_, c_, s_)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_categories_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `category_name` varchar(128) NOT NULL,
  `slug` varchar(128) NOT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `level` int(10) unsigned NOT NULL DEFAULT 1,
  `lft` int(11) NOT NULL DEFAULT 0,
  `rgt` int(11) NOT NULL DEFAULT 0,
  `path` varchar(512) DEFAULT NULL,
  `category_scope` varchar(16) NOT NULL DEFAULT 'both' COMMENT 'cms, shop, both',
  `default_sort_mode` varchar(32) NOT NULL DEFAULT 'manual_order',
  `language_code` varchar(12) NOT NULL DEFAULT '*',
  `association_key` varchar(64) DEFAULT NULL,
  `template_id` int(10) unsigned DEFAULT NULL,
  `sidebar_position` varchar(16) NOT NULL DEFAULT 'default' COMMENT 'default, left, right, both, none',
  `view_access` varchar(32) NOT NULL DEFAULT 'guest',
  `heading_tag` varchar(16) NOT NULL DEFAULT 'h1' COMMENT 'h1, h2, h3, h4, h5, h6',
  `item_heading_tag` varchar(16) NOT NULL DEFAULT 'h2' COMMENT 'h1, h2, h3, h4, h5, h6',
  `description_position` varchar(16) NOT NULL DEFAULT 'above' COMMENT 'above, below, hidden',
  `lead_items_count` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `columns_count` tinyint(3) unsigned NOT NULL DEFAULT 2,
  `show_subcategories` tinyint(1) NOT NULL DEFAULT 1,
  `description` text DEFAULT NULL,
  `image_url` varchar(255) DEFAULT NULL,
  `image_alt` varchar(255) DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` text DEFAULT NULL,
  `meta_robots` varchar(64) NOT NULL DEFAULT 'index, follow',
  `canonical_url` varchar(255) DEFAULT NULL,
  `google_product_category` varchar(255) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_categories_lang_slug` (`language_code`, `slug`),
  KEY `idx_c_categories_slug` (`slug`),
  KEY `idx_c_categories_parent` (`parent_id`),
  KEY `idx_c_categories_nested` (`lft`, `rgt`),
  KEY `idx_c_categories_path` (`path`(191)),
  KEY `idx_c_categories_lang_assoc` (`language_code`, `association_key`),
  KEY `idx_c_categories_sort` (`sort_order`),
  KEY `idx_c_categories_special_access` (`special_access`),
  CONSTRAINT `fk_c_categories_parent` FOREIGN KEY (`parent_id`)
    REFERENCES `c_mod_categories_records` (`id`) ON DELETE SET NULL,
  KEY `idx_c_mod_categories_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `p_mod_categories_records` LIKE `c_mod_categories_records`;
CREATE TABLE IF NOT EXISTS `h_mod_categories_records` LIKE `c_mod_categories_records`;
CREATE TABLE IF NOT EXISTS `s_mod_categories_records` LIKE `c_mod_categories_records`;

