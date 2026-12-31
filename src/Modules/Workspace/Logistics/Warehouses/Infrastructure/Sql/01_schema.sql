-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t2_mod_warehouses_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_code` varchar(32) NOT NULL,
  `name` varchar(128) NOT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `level` int(10) unsigned NOT NULL DEFAULT 1,
  `lft` int(11) NOT NULL DEFAULT 0,
  `rgt` int(11) NOT NULL DEFAULT 0,
  `path` varchar(512) DEFAULT NULL,
  `warehouse_type` varchar(32) NOT NULL DEFAULT 'physical',
  `warehouse_status` varchar(32) NOT NULL DEFAULT 'active',
  `feeds_cms_storefront` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `description` text DEFAULT NULL,
  `phone` varchar(64) DEFAULT NULL,
  `email` varchar(128) DEFAULT NULL,
  `address_street` varchar(255) DEFAULT NULL,
  `address_building_number` varchar(32) DEFAULT NULL,
  `address_apartment_number` varchar(32) DEFAULT NULL,
  `address_postal_code` varchar(32) DEFAULT NULL,
  `address_city` varchar(128) DEFAULT NULL,
  `address_country` varchar(64) DEFAULT NULL,
  `address_latitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical latitude (WGS-84)',
  `address_longitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical longitude (WGS-84)',
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_warehouses_code` (`warehouse_code`),
  KEY `idx_t2_warehouses_parent` (`parent_id`),
  KEY `idx_t2_warehouses_nested` (`lft`, `rgt`),
  KEY `idx_t2_warehouses_esr_status` (`special_access`, `warehouse_status`, `sort_order`, `id`),
  KEY `idx_t2_warehouses_cms_feed` (`special_access`, `feeds_cms_storefront`, `warehouse_status`),
  KEY `idx_t2_warehouses_owner` (`owner`),
  KEY `idx_t2_warehouses_created_by` (`created_by`),
  KEY `idx_t2_mod_warehouses_records_shared` (`is_shared`),
  KEY `idx_t2_warehouses_coordinates` (`address_latitude`, `address_longitude`),
  CONSTRAINT `fk_t2_warehouses_parent` FOREIGN KEY (`parent_id`)
    REFERENCES `t2_mod_warehouses_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_t2_warehouses_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_t2_warehouses_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_warehouses_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_wh_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_t2_wh_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_t2_wh_co_user` (`user_id`,`record_id`),
  KEY `idx_t2_wh_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_t2_wh_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `t2_mod_warehouses_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_warehouse_stock_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_id` int(10) unsigned NOT NULL,
  `item_type` varchar(32) NOT NULL COMMENT 'product | service | digital',
  `item_id` int(10) unsigned NOT NULL,
  `stock_quantity` decimal(18,4) NOT NULL DEFAULT 0.0000,
  `accepted_net` decimal(18,4) NOT NULL DEFAULT 0.0000,
  `reserved_net` decimal(18,4) NOT NULL DEFAULT 0.0000,
  `min_stock_level` decimal(18,4) NOT NULL DEFAULT 0.0000,
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wh_stock_wh_item` (`warehouse_id`, `item_type`, `item_id`),
  KEY `idx_wh_stock_wh_qty` (`warehouse_id`, `item_type`, `stock_quantity`, `item_id`),
  KEY `idx_wh_stock_item_wh` (`item_type`, `item_id`, `warehouse_id`),
  CONSTRAINT `fk_t2_wh_stock_warehouse`
    FOREIGN KEY (`warehouse_id`) REFERENCES `t2_mod_warehouses_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_logs_stock_ledger_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `warehouse_id` int(10) unsigned NOT NULL,
  `item_type` varchar(32) NOT NULL COMMENT 'product | service | digital',
  `item_id` int(10) unsigned NOT NULL,
  `document_module` varchar(64) NOT NULL,
  `document_id` int(10) unsigned NOT NULL,
  `document_number` varchar(64) NOT NULL DEFAULT '',
  `direction` smallint(6) NOT NULL,
  `from_status` varchar(32) NOT NULL DEFAULT '',
  `to_status` varchar(32) NOT NULL,
  `qty_delta` decimal(18,4) NOT NULL,
  `warehouse_balance_after` decimal(18,4) NOT NULL,
  `global_balance_after` decimal(18,4) NOT NULL,
  `actor_user_id` int(10) unsigned NOT NULL DEFAULT 1,
  `occurred_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_stock_ledger_item_hist` (`item_type`, `item_id`, `warehouse_id`, `occurred_at`, `id`),
  KEY `idx_stock_ledger_wh_hist` (`warehouse_id`, `occurred_at`, `id`),
  KEY `idx_stock_ledger_doc` (`document_module`, `document_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
