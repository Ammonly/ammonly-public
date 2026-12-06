-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Products - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_products_records
CREATE TABLE IF NOT EXISTS `c_mod_products_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_no` varchar(64) DEFAULT NULL,
  `product_name` varchar(255) NOT NULL,
  `product_status` varchar(32) NOT NULL DEFAULT 'planned',
  `category` varchar(64) DEFAULT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `purchase_price` decimal(15,2) DEFAULT NULL,
  `sales_price` decimal(15,2) NOT NULL DEFAULT 0.00,
  `unit` varchar(32) NOT NULL DEFAULT 'pcs',
  `quantity_format` varchar(32) NOT NULL DEFAULT 'integer',
  `default_tax_rate_id` int(10) unsigned DEFAULT NULL,
  `is_for_sale` tinyint(1) NOT NULL DEFAULT 1,
  `supplier_id` int(10) unsigned DEFAULT NULL COMMENT 'Linked supplier / manufacturer [1:M]',
  `manufacturer` varchar(64) DEFAULT NULL,
  `planned_sales_date` date DEFAULT NULL,
  `sales_start_date` date DEFAULT NULL,
  `sales_end_date` date DEFAULT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `pkwiu` varchar(32) DEFAULT NULL,
  `cn_code` varchar(32) DEFAULT NULL,
  `gtin_ean` varchar(32) DEFAULT NULL,
  `default_gtu_code` varchar(16) DEFAULT NULL,
  `is_mpp_annex15` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `serial_number` varchar(128) DEFAULT NULL,
  `barcode` varchar(64) DEFAULT NULL,
  `barcode_type` enum('ean13','upca','code128','code39','qr','custom') NOT NULL DEFAULT 'ean13',
  `gs1_digital_link` varchar(255) DEFAULT NULL,
  `weight_net` decimal(10,3) DEFAULT NULL COMMENT 'Net weight in kg',
  `weight_gross` decimal(10,3) DEFAULT NULL COMMENT 'Gross weight in kg',
  `length_cm` decimal(8,2) DEFAULT NULL COMMENT 'Length in cm',
  `width_cm` decimal(8,2) DEFAULT NULL COMMENT 'Width in cm',
  `height_cm` decimal(8,2) DEFAULT NULL COMMENT 'Height in cm',
  `volume_m3` decimal(10,4) DEFAULT NULL COMMENT 'Volume in cubic meters',
  `parcel_size_inpost` enum('none','A','B','C') NOT NULL DEFAULT 'none',
  `is_stackable` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Can be stacked on pallets',
  `units_per_pallet` int(10) unsigned DEFAULT NULL COMMENT 'Pallet capacity',
  `batch_number` varchar(64) DEFAULT NULL,
  `website_url` varchar(255) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'Gallery images and thumbnails metadata' CHECK (json_valid(`images`)),
  `short_description` text DEFAULT NULL,
  `full_description` mediumtext DEFAULT NULL,
  `gpsr_safety_warnings` text DEFAULT NULL,
  `ce_certificate_url` varchar(255) DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_products_status` (`product_status`),
  KEY `idx_products_category` (`category`),
  KEY `idx_products_category_id` (`category_id`),
  KEY `idx_products_supplier` (`supplier_id`),
  KEY `idx_products_sku` (`sku`),
  KEY `idx_products_barcode` (`barcode`),
  KEY `idx_products_default_tax` (`default_tax_rate_id`),
  KEY `idx_products_manufacturer` (`manufacturer`),
  KEY `idx_products_dates` (`sales_start_date`,`sales_end_date`),
  KEY `idx_products_owner` (`owner`),
  KEY `idx_products_created_by` (`created_by`),
  KEY `idx_products_catalog_search` (`special_access`,`product_name`,`id`),
  CONSTRAINT `fk_products_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_products_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  KEY `idx_c_mod_products_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_services_records
CREATE TABLE IF NOT EXISTS `c_mod_services_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `service_no` varchar(64) DEFAULT NULL,
  `service_name` varchar(255) NOT NULL,
  `service_status` varchar(32) NOT NULL DEFAULT 'planned',
  `category` varchar(64) DEFAULT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `purchase_price` decimal(15,2) DEFAULT NULL,
  `sales_price` decimal(15,2) NOT NULL DEFAULT 0.00,
  `unit` varchar(32) NOT NULL DEFAULT 'h',
  `quantity_format` varchar(32) NOT NULL DEFAULT 'decimal_2',
  `default_tax_rate_id` int(10) unsigned DEFAULT NULL,
  `is_for_sale` tinyint(1) NOT NULL DEFAULT 1,
  `supplier_id` int(10) unsigned DEFAULT NULL COMMENT 'Linked supplier / contractor [1:M]',
  `manufacturer` varchar(64) DEFAULT NULL,
  `planned_sales_date` date DEFAULT NULL,
  `sales_start_date` date DEFAULT NULL,
  `sales_end_date` date DEFAULT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `pkwiu` varchar(32) DEFAULT NULL,
  `cn_code` varchar(32) DEFAULT NULL,
  `gtin_ean` varchar(32) DEFAULT NULL,
  `default_gtu_code` varchar(16) DEFAULT NULL,
  `is_mpp_annex15` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `serial_number` varchar(128) DEFAULT NULL,
  `batch_number` varchar(64) DEFAULT NULL,
  `website_url` varchar(255) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'Gallery images and thumbnails metadata' CHECK (json_valid(`images`)),
  `short_description` text DEFAULT NULL,
  `full_description` mediumtext DEFAULT NULL,
  `gpsr_safety_warnings` text DEFAULT NULL,
  `ce_certificate_url` varchar(255) DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_services_status` (`service_status`),
  KEY `idx_services_category` (`category`),
  KEY `idx_services_category_id` (`category_id`),
  KEY `idx_services_supplier` (`supplier_id`),
  KEY `idx_services_sku` (`sku`),
  KEY `idx_services_default_tax` (`default_tax_rate_id`),
  KEY `idx_services_manufacturer` (`manufacturer`),
  KEY `idx_services_dates` (`sales_start_date`,`sales_end_date`),
  KEY `idx_services_owner` (`owner`),
  KEY `idx_services_created_by` (`created_by`),
  KEY `idx_services_catalog_search` (`special_access`,`service_name`,`id`),
  CONSTRAINT `fk_services_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_services_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  KEY `idx_c_mod_services_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_rel_products_tax_rates
CREATE TABLE IF NOT EXISTS `c_rel_products_tax_rates` (
  `product_id` int(10) unsigned NOT NULL,
  `tax_rate_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`product_id`,`tax_rate_id`),
  KEY `idx_rel_prod_tax` (`tax_rate_id`),
  CONSTRAINT `fk_c_rel_prod_tax_prod`
    FOREIGN KEY (`product_id`) REFERENCES `c_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_rel_services_tax_rates
CREATE TABLE IF NOT EXISTS `c_rel_services_tax_rates` (
  `service_id` int(10) unsigned NOT NULL,
  `tax_rate_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`service_id`,`tax_rate_id`),
  KEY `idx_rel_serv_tax` (`tax_rate_id`),
  CONSTRAINT `fk_c_rel_serv_tax_serv`
    FOREIGN KEY (`service_id`) REFERENCES `c_mod_services_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Drop legacy compatibility views
