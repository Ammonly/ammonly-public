-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Catalog - Entities Schema
-- Table prefix: s_
-- ============================================================================

-- Table: s_mod_suppliers_records (Storefront suppliers, manufacturers, and brands)
CREATE TABLE IF NOT EXISTS `s_mod_suppliers_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_supplier_id` int(10) unsigned DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `slug` varchar(128) NOT NULL,
  `logo_url` varchar(255) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `email` varchar(128) DEFAULT NULL,
  `postal_address` varchar(512) DEFAULT NULL,
  `country_code` varchar(2) DEFAULT NULL,
  `eu_responsible_name` varchar(255) DEFAULT NULL,
  `eu_responsible_address` varchar(512) DEFAULT NULL,
  `eu_responsible_email` varchar(191) DEFAULT NULL,
  `safety_info` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `is_public` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_suppliers_slug` (`slug`),
  KEY `idx_shop_suppliers_crm_id` (`crm_supplier_id`),
  KEY `idx_shop_suppliers_public` (`is_public`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_products_records (E-commerce products catalog)
CREATE TABLE IF NOT EXISTS `s_mod_products_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_product_id` int(10) unsigned DEFAULT NULL,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `google_product_category` varchar(255) DEFAULT NULL,
  `sales_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `sales_price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `regular_price_gross` decimal(15,2) DEFAULT NULL,
  `tax_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(3) NOT NULL DEFAULT 'EUR',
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
  `co_owners` JSON DEFAULT NULL,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_products_slug` (`slug`),
  KEY `idx_shop_products_crm_id` (`crm_product_id`),
  KEY `idx_shop_products_supplier` (`supplier_id`),
  KEY `idx_shop_products_category` (`category_id`),
  KEY `idx_shop_products_sale` (`is_for_sale`,`sale_start_date`,`sale_end_date`),
  KEY `idx_shop_products_sku` (`sku`),
  KEY `idx_shop_products_featured` (`is_featured`),
  KEY `idx_shop_products_access` (`special_access`),
  KEY `idx_shop_products_esr_cat` (`special_access`, `is_for_sale`, `category_id`, `id`),
  KEY `idx_shop_products_esr_feat` (`special_access`, `is_for_sale`, `is_featured`, `id`),
  CONSTRAINT `fk_shop_prod_cat` FOREIGN KEY (`category_id`)
    REFERENCES `s_mod_categories_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_shop_prod_supplier` FOREIGN KEY (`supplier_id`)
    REFERENCES `s_mod_suppliers_records` (`id`) ON DELETE SET NULL,
  KEY `idx_s_mod_products_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_services_records (E-commerce services catalog)
CREATE TABLE IF NOT EXISTS `s_mod_services_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_service_id` int(10) unsigned DEFAULT NULL,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `service_name` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `google_product_category` varchar(255) DEFAULT NULL,
  `sales_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `sales_price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `tax_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(3) NOT NULL DEFAULT 'EUR',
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
  `co_owners` JSON DEFAULT NULL,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_services_slug` (`slug`),
  KEY `idx_shop_services_crm_id` (`crm_service_id`),
  KEY `idx_shop_services_supplier` (`supplier_id`),
  KEY `idx_shop_services_category` (`category_id`),
  KEY `idx_shop_services_sale` (`is_for_sale`,`sale_start_date`,`sale_end_date`),
  KEY `idx_shop_services_sku` (`sku`),
  KEY `idx_shop_services_esr_cat` (`special_access`, `is_for_sale`, `category_id`, `id`),
  CONSTRAINT `fk_shop_serv_cat` FOREIGN KEY (`category_id`)
    REFERENCES `s_mod_categories_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_shop_serv_supplier` FOREIGN KEY (`supplier_id`)
    REFERENCES `s_mod_suppliers_records` (`id`) ON DELETE SET NULL,
  KEY `idx_s_mod_services_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_product_attributes_records (Variant attributes: Size, Color, Version)
CREATE TABLE IF NOT EXISTS `s_mod_product_attributes_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `attribute_name` varchar(64) NOT NULL,
  `attribute_code` varchar(64) NOT NULL,
  `options_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    COMMENT 'Options list JSON' CHECK (json_valid(`options_json`)),
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_shop_attr_product` (`product_id`),
  KEY `idx_shop_attr_code_prod` (`attribute_code`, `product_id`),
  CONSTRAINT `fk_shop_attr_prod` FOREIGN KEY (`product_id`)
    REFERENCES `s_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_product_variants_records (Product concrete SKUs and variant combinations)
CREATE TABLE IF NOT EXISTS `s_mod_product_variants_records` (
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
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_variant_sku` (`variant_sku`),
  KEY `idx_shop_variant_prod` (`product_id`),
  KEY `idx_shop_variant_active` (`is_active`),
  KEY `idx_shop_variant_prod_active` (`product_id`, `is_active`, `id`),
  CONSTRAINT `fk_shop_var_prod` FOREIGN KEY (`product_id`)
    REFERENCES `s_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_product_media_records (WebP Gallery images and thumbnails)
CREATE TABLE IF NOT EXISTS `s_mod_product_media_records` (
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
  KEY `idx_shop_media_prod` (`product_id`),
  KEY `idx_shop_media_var` (`variant_id`),
  KEY `idx_shop_media_order` (`sort_order`),
  CONSTRAINT `fk_shop_media_prod` FOREIGN KEY (`product_id`)
    REFERENCES `s_mod_products_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_shop_media_var` FOREIGN KEY (`variant_id`)
    REFERENCES `s_mod_product_variants_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_price_history_records (Omnibus price history tracking)
CREATE TABLE IF NOT EXISTS `s_mod_price_history_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(3) NOT NULL DEFAULT 'EUR',
  `valid_from` datetime NOT NULL DEFAULT current_timestamp(),
  `valid_to` datetime DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_price_hist_lookup` (`product_id`, `variant_id`, `valid_from`, `price_gross`),
  KEY `idx_price_hist_window` (`product_id`, `valid_from`, `valid_to`),
  CONSTRAINT `fk_price_hist_prod` FOREIGN KEY (`product_id`)
    REFERENCES `s_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_product_translations_records (1:M localized marketing & SEO copy per physical product SKU)
CREATE TABLE IF NOT EXISTS `s_mod_product_translations_records` (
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
  UNIQUE KEY `uniq_shop_prod_trans_lang` (`product_id`, `language_code`),
  UNIQUE KEY `uniq_shop_prod_trans_slug` (`language_code`, `slug`),
  KEY `idx_shop_prod_trans_lookup` (`slug`, `language_code`),
  CONSTRAINT `fk_shop_prod_trans_prod` FOREIGN KEY (`product_id`)
    REFERENCES `s_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_service_translations_records (1:M localized marketing & SEO copy per service SKU)
CREATE TABLE IF NOT EXISTS `s_mod_service_translations_records` (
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
  UNIQUE KEY `uniq_shop_serv_trans_lang` (`service_id`, `language_code`),
  UNIQUE KEY `uniq_shop_serv_trans_slug` (`language_code`, `slug`),
  KEY `idx_shop_serv_trans_lookup` (`slug`, `language_code`),
  CONSTRAINT `fk_shop_serv_trans_serv` FOREIGN KEY (`service_id`)
    REFERENCES `s_mod_services_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
