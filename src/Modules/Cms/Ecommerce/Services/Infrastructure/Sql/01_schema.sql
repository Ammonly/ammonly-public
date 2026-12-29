-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Services - Entities Schema (Module 121)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_services_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `service_name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `google_product_category` varchar(255) DEFAULT NULL,
  `sales_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `sales_price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `tax_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `tax_class` varchar(24) NOT NULL DEFAULT 'standard',
  `currency` varchar(3) NOT NULL DEFAULT '',
  `unit` varchar(32) NOT NULL DEFAULT 'h',
  `is_for_sale` tinyint(1) NOT NULL DEFAULT 1,
  `sale_start_date` date DEFAULT NULL,
  `sale_end_date` date DEFAULT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `thumbnail_url` varchar(255) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'Gallery images JSON list' CHECK (json_valid(`images`)),
  `short_description` text DEFAULT NULL,
  `full_description` mediumtext DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `owner` INT(11) UNSIGNED DEFAULT NULL,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_services_slug` (`slug`),
  KEY `idx_cms_services_supplier` (`supplier_id`),
  KEY `idx_cms_services_category` (`category_id`),
  KEY `idx_cms_services_sale` (`is_for_sale`,`sale_start_date`,`sale_end_date`),
  KEY `idx_cms_services_sku` (`sku`),
  KEY `idx_cms_services_esr_cat` (`special_access`, `is_for_sale`, `category_id`, `id`),
  CONSTRAINT `fk_cms_serv_cat` FOREIGN KEY (`category_id`)
    REFERENCES `t3_mod_categories_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cms_serv_supplier` FOREIGN KEY (`supplier_id`)
    REFERENCES `t3_mod_suppliers_records` (`id`) ON DELETE SET NULL,
  KEY `idx_t3_mod_services_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_service_translations_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `service_id` int(10) unsigned NOT NULL,
  `language_code` varchar(12) NOT NULL,
  `service_name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `unit` varchar(32) DEFAULT NULL,
  `short_description` text DEFAULT NULL,
  `full_description` mediumtext DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_serv_trans_lang` (`service_id`, `language_code`),
  UNIQUE KEY `uniq_cms_serv_trans_slug` (`language_code`, `slug`),
  KEY `idx_cms_serv_trans_lookup` (`slug`, `language_code`),
  CONSTRAINT `fk_cms_serv_trans_serv` FOREIGN KEY (`service_id`)
    REFERENCES `t3_mod_services_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
