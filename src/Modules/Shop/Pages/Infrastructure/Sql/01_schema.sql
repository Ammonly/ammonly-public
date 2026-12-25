-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Pages - Multi-Tier CMS Pages Schema (p_, h_, c_, s_)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `s_mod_pages_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `subtitle` varchar(255) DEFAULT NULL,
  `name` varchar(255) NOT NULL DEFAULT '',
  `slug` varchar(128) NOT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `tags` text DEFAULT NULL,
  `language_code` varchar(12) NOT NULL DEFAULT 'en',
  `association_key` varchar(64) DEFAULT NULL,
  `template_id` int(10) unsigned DEFAULT NULL,
  `sidebar_position` varchar(16) NOT NULL DEFAULT 'default' COMMENT 'default, left, right, both, none',
  `view_access` varchar(255) NOT NULL DEFAULT 'guest',
  `allowed_profile_ids` JSON DEFAULT NULL,
  `allowed_access_ids` JSON DEFAULT NULL,
  `title_tag` varchar(16) NOT NULL DEFAULT 'h1' COMMENT 'h1, h2, h3, h4, h5, h6',
  `intro_display_mode` varchar(24) NOT NULL DEFAULT 'both' COMMENT 'both, list_only, article_only, hidden',
  `intro_tag` varchar(24) NOT NULL DEFAULT 'callout' COMMENT 'callout, p_lead, blockquote, h2_lead',
  `info_block_position` varchar(16) NOT NULL DEFAULT 'above' COMMENT 'above, below, both, hidden',
  `show_toc` tinyint(1) NOT NULL DEFAULT 0,
  `image_url` varchar(255) DEFAULT NULL,
  `image_alt` varchar(255) DEFAULT NULL,
  `icon_class` varchar(64) DEFAULT NULL,
  `author_name` varchar(128) DEFAULT 'Editorial Team',
  `hits` int(10) unsigned NOT NULL DEFAULT 0,
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `featured_order` int(10) unsigned NOT NULL DEFAULT 0,
  `featured_up` datetime DEFAULT NULL,
  `featured_down` datetime DEFAULT NULL,
  `publish_up` datetime DEFAULT NULL,
  `publish_down` datetime DEFAULT NULL,
  `schema_type` varchar(32) NOT NULL DEFAULT 'Article',
  `meta_robots` varchar(64) NOT NULL DEFAULT 'index, follow',
  `canonical_url` varchar(255) DEFAULT NULL,
  `layout_config_json` longtext DEFAULT NULL,
  `display_options_json` JSON DEFAULT NULL,
  `form_schema_json` LONGTEXT DEFAULT NULL
    CHECK (`form_schema_json` IS NULL OR json_valid(`form_schema_json`)),
  `content` mediumtext NOT NULL,
  `excerpt` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` text DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_pages_lang_slug` (`language_code`, `slug`),
  KEY `idx_shop_pages_slug` (`slug`),
  KEY `idx_shop_pages_name` (`name`),
  KEY `idx_shop_pages_category` (`category_id`),
  KEY `idx_shop_pages_lang_assoc` (`language_code`, `association_key`),
  KEY `idx_shop_pages_featured` (`is_featured`, `featured_order`),
  KEY `idx_shop_pages_status` (`status`),
  KEY `idx_shop_pages_active` (`is_active`),
  KEY `idx_shop_pages_order` (`sort_order`),
  KEY `idx_shop_pages_created_by` (`created_by`),
  KEY `idx_shop_pages_owner` (`owner`),
  KEY `idx_s_mod_pages_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `p_mod_pages_records` LIKE `s_mod_pages_records`;
CREATE TABLE IF NOT EXISTS `h_mod_pages_records` LIKE `s_mod_pages_records`;
CREATE TABLE IF NOT EXISTS `c_mod_pages_records` LIKE `s_mod_pages_records`;

