-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Catalog - SmartSearch 2.0 Index, Synonyms & Analytics
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_search_documents` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `entity_type` enum('product','service','category','article') NOT NULL DEFAULT 'product',
  `entity_id` int(10) unsigned NOT NULL,
  `language_code` varchar(12) NOT NULL DEFAULT '*',
  `category_id` int(10) unsigned DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `summary` text DEFAULT NULL,
  `normalized_text` mediumtext NOT NULL COMMENT 'Diacritic-folded, SKU-normalized, trigram-ready text',
  `sku_code` varchar(64) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `brand_name` varchar(255) DEFAULT NULL,
  `thumbnail_url` varchar(255) DEFAULT NULL,
  `price_gross` decimal(15,2) DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT '',
  `is_available` tinyint(1) NOT NULL DEFAULT 1,
  `boost_weight` int(10) unsigned NOT NULL DEFAULT 100,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_search_doc` (`entity_type`,`entity_id`,`language_code`),
  KEY `idx_cms_search_lang_avail` (`language_code`,`is_available`,`special_access`,`boost_weight`),
  KEY `idx_cms_search_sku` (`sku_code`),
  KEY `idx_cms_search_barcode` (`barcode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_search_synonyms_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `language_code` varchar(12) NOT NULL DEFAULT '*',
  `source_term` varchar(128) NOT NULL,
  `expanded_terms` varchar(512) NOT NULL COMMENT 'Comma-separated synonym terms',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_synonym_term` (`language_code`,`source_term`),
  KEY `idx_cms_synonym_access` (`special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_search_zero_results_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `language_code` varchar(12) NOT NULL DEFAULT 'en',
  `normalized_query` varchar(191) NOT NULL,
  `raw_query` varchar(255) NOT NULL,
  `hits_count` int(10) unsigned NOT NULL DEFAULT 1,
  `last_searched_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_zero_search` (`language_code`,`normalized_query`),
  KEY `idx_cms_zero_hits` (`hits_count`,`last_searched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_analytics_counters_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `metric_key` varchar(64) NOT NULL,
  `metric_date` date NOT NULL,
  `hits_count` int(10) unsigned NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_analytics_day` (`metric_key`,`metric_date`),
  KEY `idx_cms_analytics_access_date` (`special_access`, `metric_date`, `metric_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
