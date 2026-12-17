-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/SoldItems - Schema (Module 92: Sold Items)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_sold_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `sold_item_no` varchar(64) DEFAULT NULL,
  `sold_item_name` varchar(255) NOT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `catalog_item_ref` varchar(128) DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `digital_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `identifier` varchar(255) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `sold_date` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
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
  UNIQUE KEY `uk_c_sold_items_no` (`sold_item_no`),
  KEY `idx_sold_items_type_list` (`special_access`,`item_type`,`id`),
  KEY `idx_sold_items_status` (`status`),
  KEY `idx_sold_items_company_id` (`company_id`),
  KEY `idx_sold_items_product_id` (`product_id`),
  KEY `idx_sold_items_service_id` (`service_id`),
  KEY `idx_sold_items_digital_id` (`digital_id`),
  KEY `idx_sold_items_contract_id` (`contract_id`),
  KEY `idx_sold_items_ticket_id` (`ticket_id`),
  KEY `idx_sold_items_order_id` (`order_id`),
  KEY `idx_sold_items_identifier` (`identifier`),
  KEY `idx_sold_items_dates` (`sold_date`,`expiry_date`),
  KEY `idx_sold_items_owner` (`owner`),
  KEY `idx_sold_items_created_by` (`created_by`),
  CONSTRAINT `fk_sold_items_company`
    FOREIGN KEY (`company_id`) REFERENCES `c_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sold_items_product`
    FOREIGN KEY (`product_id`) REFERENCES `c_mod_products_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sold_items_service`
    FOREIGN KEY (`service_id`) REFERENCES `c_mod_services_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sold_items_digital`
    FOREIGN KEY (`digital_id`) REFERENCES `c_mod_digitals_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sold_items_contract`
    FOREIGN KEY (`contract_id`) REFERENCES `c_mod_contracts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sold_items_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_sold_items_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  KEY `idx_c_mod_sold_items_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_sold_items_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_sitm_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_c_sitm_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_c_sitm_co_user` (`user_id`),
  KEY `idx_c_sitm_co_structure` (`structure_id`),
  CONSTRAINT `fk_c_sitm_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `c_mod_sold_items_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_sold_items_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_c_sitm_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_c_sitm_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_c_sitm_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_sold_items_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
