-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Products - Entities Schema (Module 120)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_products_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `google_product_category` varchar(255) DEFAULT NULL,
  `sales_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `sales_price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `regular_price_gross` decimal(15,2) DEFAULT NULL,
  `tax_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `tax_class` varchar(24) NOT NULL DEFAULT 'standard',
  `currency` varchar(3) NOT NULL DEFAULT '',
  `unit` varchar(32) NOT NULL DEFAULT 'pcs',
  `unit_price_factor` decimal(10,4) DEFAULT NULL,
  `unit_price_base` varchar(32) DEFAULT NULL,
  `is_for_sale` tinyint(1) NOT NULL DEFAULT 1,
  `is_digital_or_custom` tinyint(1) NOT NULL DEFAULT 0,
  `sale_start_date` date DEFAULT NULL,
  `sale_end_date` date DEFAULT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `weight_kg` decimal(10,3) DEFAULT NULL,
  `parcel_size` varchar(16) DEFAULT 'standard',
  `gpsr_safety_warnings` text DEFAULT NULL,
  `ce_certificate_url` varchar(255) DEFAULT NULL,
  `cpq_schema_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'CPQ custom personalization fields JSON' CHECK (json_valid(`cpq_schema_json`)),
  `thumbnail_url` varchar(255) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'Gallery images JSON list' CHECK (json_valid(`images`)),
  `short_description` text DEFAULT NULL,
  `full_description` mediumtext DEFAULT NULL,
  `has_variants` tinyint(1) NOT NULL DEFAULT 0,
  `stock_quantity` int(11) NOT NULL DEFAULT 0,
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `owner` INT(11) UNSIGNED DEFAULT NULL,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_products_slug` (`slug`),
  KEY `idx_cms_products_supplier` (`supplier_id`),
  KEY `idx_cms_products_category` (`category_id`),
  KEY `idx_cms_products_sale` (`is_for_sale`,`sale_start_date`,`sale_end_date`),
  KEY `idx_cms_products_sku` (`sku`),
  KEY `idx_cms_products_featured` (`is_featured`),
  KEY `idx_cms_products_esr_cat` (`special_access`, `is_for_sale`, `category_id`, `id`),
  KEY `idx_cms_products_esr_feat` (`special_access`, `is_for_sale`, `is_featured`, `id`),
  CONSTRAINT `fk_cms_prod_cat` FOREIGN KEY (`category_id`)
    REFERENCES `t3_mod_categories_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cms_prod_supplier` FOREIGN KEY (`supplier_id`)
    REFERENCES `t3_mod_suppliers_records` (`id`) ON DELETE SET NULL,
  KEY `idx_t3_mod_products_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_product_attributes_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `attribute_name` varchar(64) NOT NULL,
  `attribute_code` varchar(64) NOT NULL,
  `options_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    COMMENT 'Options list JSON' CHECK (json_valid(`options_json`)),
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_cms_attr_product` (`product_id`),
  KEY `idx_cms_attr_code_prod` (`attribute_code`, `product_id`),
  CONSTRAINT `fk_cms_attr_prod` FOREIGN KEY (`product_id`)
    REFERENCES `t3_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_product_variants_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `variant_sku` varchar(64) NOT NULL,
  `variant_name` varchar(128) NOT NULL,
  `attributes_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    COMMENT 'Key-value map of selected attribute options' CHECK (json_valid(`attributes_json`)),
  `price_override_gross` decimal(15,2) DEFAULT NULL,
  `price_override_net` decimal(15,2) DEFAULT NULL,
  `stock_quantity` int(11) NOT NULL DEFAULT 50,
  `weight_kg` decimal(10,3) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `thumbnail_url` varchar(255) DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_variant_sku` (`variant_sku`),
  KEY `idx_cms_variant_prod` (`product_id`),
  KEY `idx_cms_variant_access` (`special_access`),
  KEY `idx_cms_variant_prod_access` (`product_id`, `special_access`, `id`),
  CONSTRAINT `fk_cms_var_prod` FOREIGN KEY (`product_id`)
    REFERENCES `t3_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_product_media_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `file_name` varchar(255) NOT NULL,
  `original_url` varchar(255) NOT NULL,
  `thumbnail_url` varchar(255) NOT NULL,
  `webp_url` varchar(255) DEFAULT NULL,
  `alt_text` varchar(255) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_cms_media_prod` (`product_id`),
  KEY `idx_cms_media_var` (`variant_id`),
  KEY `idx_cms_media_order` (`sort_order`),
  CONSTRAINT `fk_cms_media_prod` FOREIGN KEY (`product_id`)
    REFERENCES `t3_mod_products_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cms_media_var` FOREIGN KEY (`variant_id`)
    REFERENCES `t3_mod_product_variants_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_price_history_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(3) NOT NULL DEFAULT '',
  `valid_from` datetime NOT NULL DEFAULT current_timestamp(),
  `valid_to` datetime DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_price_hist_lookup` (`product_id`, `variant_id`, `valid_from`, `price_gross`),
  KEY `idx_price_hist_window` (`product_id`, `valid_from`, `valid_to`),
  CONSTRAINT `fk_price_hist_prod` FOREIGN KEY (`product_id`)
    REFERENCES `t3_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_product_translations_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `language_code` varchar(12) NOT NULL,
  `product_name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `unit` varchar(32) DEFAULT NULL,
  `short_description` text DEFAULT NULL,
  `full_description` mediumtext DEFAULT NULL,
  `meta_title` varchar(255) DEFAULT NULL,
  `meta_description` text DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_prod_trans_lang` (`product_id`, `language_code`),
  UNIQUE KEY `uniq_cms_prod_trans_slug` (`language_code`, `slug`),
  KEY `idx_cms_prod_trans_lookup` (`slug`, `language_code`),
  CONSTRAINT `fk_cms_prod_trans_prod` FOREIGN KEY (`product_id`)
    REFERENCES `t3_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
