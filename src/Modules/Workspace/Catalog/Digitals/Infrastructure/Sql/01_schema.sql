-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Digitals - Schema (Module 99: Digitals)
-- ============================================================================

-- Table: t2_mod_digitals_records
CREATE TABLE IF NOT EXISTS `t2_mod_digitals_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `digital_no` varchar(64) DEFAULT NULL,
  `digital_name` varchar(255) NOT NULL,
  `digital_status` varchar(32) NOT NULL DEFAULT 'planned',
  `category` varchar(64) DEFAULT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `purchase_price` decimal(15,2) DEFAULT NULL,
  `sales_price` decimal(15,2) NOT NULL DEFAULT 0.00,
  `unit` varchar(32) NOT NULL DEFAULT 'pcs',
  `quantity_format` varchar(32) NOT NULL DEFAULT 'integer',
  `default_tax_rate_id` int(10) unsigned DEFAULT NULL,
  `is_for_sale` tinyint(1) NOT NULL DEFAULT 1,
  `allow_negative_stock` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `stock_quantity` decimal(18,4) NOT NULL DEFAULT 0.0000,
  `stock_reserved_net` decimal(18,4) NOT NULL DEFAULT 0.0000,
  `min_stock_level` decimal(18,4) NOT NULL DEFAULT 0.0000,
  `stock_min_diff` decimal(18,4) NOT NULL DEFAULT 0.0000,
  `supplier_id` int(10) unsigned DEFAULT NULL COMMENT 'Linked supplier / publisher [1:M]',
  `manufacturer` varchar(64) DEFAULT NULL,
  `planned_sales_date` date DEFAULT NULL,
  `sales_start_date` date DEFAULT NULL,
  `sales_end_date` date DEFAULT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `serial_number` varchar(128) DEFAULT NULL,
  `batch_number` varchar(64) DEFAULT NULL,
  `website_url` varchar(255) DEFAULT NULL,
  `images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'Gallery images and thumbnails metadata' CHECK (json_valid(`images`)),
  `short_description` text DEFAULT NULL,
  `full_description` mediumtext DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_digitals_no` (`digital_no`),
  KEY `idx_digitals_status` (`digital_status`),
  KEY `idx_digitals_category` (`category`),
  KEY `idx_digitals_category_id` (`category_id`),
  KEY `idx_digitals_supplier` (`supplier_id`),
  KEY `idx_digitals_sku` (`sku`),
  KEY `idx_digitals_default_tax` (`default_tax_rate_id`),
  KEY `idx_digitals_manufacturer` (`manufacturer`),
  KEY `idx_digitals_dates` (`sales_start_date`,`sales_end_date`),
  KEY `idx_digitals_owner` (`owner`),
  KEY `idx_digitals_created_by` (`created_by`),
  KEY `idx_digitals_catalog_search` (`special_access`,`digital_name`,`id`),
  KEY `idx_digitals_esr_stock` (`special_access`,`is_for_sale`,`stock_quantity`,`id`),
  KEY `idx_digitals_esr_status_stock` (`special_access`,`digital_status`,`stock_quantity`,`id`),
  KEY `idx_digitals_esr_min_diff` (`special_access`,`stock_min_diff`,`id`),
  CONSTRAINT `fk_digitals_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_digitals_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`),
  KEY `idx_t2_mod_digitals_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_digitals_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_dig_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_t2_dig_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_t2_dig_co_user` (`user_id`),
  KEY `idx_t2_dig_co_structure` (`structure_id`),
  CONSTRAINT `fk_t2_dig_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `t2_mod_digitals_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_rel_digitals_tax_rates
CREATE TABLE IF NOT EXISTS `t2_rel_digitals_tax_rates` (
  `digital_id` int(10) unsigned NOT NULL,
  `tax_rate_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`digital_id`,`tax_rate_id`),
  KEY `idx_rel_dig_tax` (`tax_rate_id`),
  CONSTRAINT `fk_t2_rel_dig_tax_dig`
    FOREIGN KEY (`digital_id`) REFERENCES `t2_mod_digitals_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
