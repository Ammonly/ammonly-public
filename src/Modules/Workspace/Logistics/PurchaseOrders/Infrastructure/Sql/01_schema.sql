-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t2_mod_purchase_orders_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `po_number` varchar(64) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `po_status` varchar(32) NOT NULL DEFAULT 'draft',
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `source_order_id` int(10) unsigned DEFAULT NULL,
  `order_date` date NOT NULL,
  `expected_delivery_date` date DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT '',
  `currency_id` int(10) unsigned NOT NULL DEFAULT 1,
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `currency_mode` varchar(32) NOT NULL DEFAULT 'global',
  `currency_rate_date` date DEFAULT NULL,
  `currency_table_no` varchar(64) DEFAULT NULL,
  `discount_mode` varchar(32) NOT NULL DEFAULT 'global',
  `tax_mode` varchar(32) NOT NULL DEFAULT 'global',
  `subtotal` decimal(19,2) NOT NULL DEFAULT 0.00,
  `discount_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `tax_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `paid_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `remaining_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `payment_status` varchar(32) NOT NULL DEFAULT 'unpaid',
  `settled_cost_net` decimal(19,2) NOT NULL DEFAULT 0.00,
  `remaining_cost_net` decimal(19,2) NOT NULL DEFAULT 0.00,
  `cost_settlement_status` varchar(32) NOT NULL DEFAULT 'unsettled',
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_po_number` (`po_number`),
  KEY `idx_t2_po_esr_list` (`special_access`, `po_status`, `order_date` DESC, `id` DESC),
  KEY `idx_t2_po_esr_wh` (`special_access`, `warehouse_id`, `po_status`, `order_date` DESC),
  KEY `idx_t2_po_supplier` (`supplier_id`, `order_date` DESC),
  KEY `idx_t2_po_source_ord` (`source_order_id`),
  KEY `idx_t2_po_contact` (`contact_id`),
  KEY `idx_t2_po_cost_status` (`cost_settlement_status`),
  KEY `idx_t2_po_owner` (`owner`),
  KEY `idx_t2_po_created_by` (`created_by`),
  KEY `idx_t2_mod_purchase_orders_records_shared` (`is_shared`),
  CONSTRAINT `fk_t2_po_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `t2_mod_warehouses_records` (`id`),
  CONSTRAINT `fk_t2_po_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_t2_po_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_purchase_orders_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_po_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_t2_po_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_t2_po_co_user` (`user_id`,`record_id`),
  KEY `idx_t2_po_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_t2_po_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `t2_mod_purchase_orders_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_purchase_orders_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_t2_po_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_t2_po_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_t2_po_rel_rec`
    FOREIGN KEY (`record_id`) REFERENCES `t2_mod_purchase_orders_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_rel_purchase_orders_contacts_records` (
  `purchase_order_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`purchase_order_id`, `contact_id`),
  KEY `idx_rel_po_contact` (`contact_id`),
  CONSTRAINT `fk_t2_rel_po_cnt_doc`
    FOREIGN KEY (`purchase_order_id`) REFERENCES `t2_mod_purchase_orders_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_rel_purchase_orders_payments_records` (
  `purchase_order_id` int(10) unsigned NOT NULL,
  `payment_id` int(10) unsigned NOT NULL,
  `allocated_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocation_date` date DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`purchase_order_id`, `payment_id`),
  KEY `idx_rel_po_pay_payment` (`payment_id`, `purchase_order_id`),
  CONSTRAINT `fk_t2_rel_po_pay_doc`
    FOREIGN KEY (`purchase_order_id`) REFERENCES `t2_mod_purchase_orders_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_purchase_orders_line_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `item_id` int(10) unsigned DEFAULT NULL,
  `group_name` varchar(128) DEFAULT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `item_name` varchar(255) NOT NULL DEFAULT '',
  `sku` varchar(64) DEFAULT NULL,
  `line_uuid` varchar(50) DEFAULT NULL,
  `currency` varchar(10) NOT NULL DEFAULT '',
  `exchange_rate` decimal(18,8) NOT NULL DEFAULT 1.00000000,
  `currency_rate_date` date DEFAULT NULL,
  `currency_table_no` varchar(64) DEFAULT NULL,
  `unit` varchar(32) NOT NULL DEFAULT 'pcs',
  `quantity_format` varchar(32) NOT NULL DEFAULT 'decimal_2',
  `quantity` decimal(18,4) NOT NULL DEFAULT 1.0000,
  `unit_price` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `unit_price_gross` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `discount_mode` varchar(20) NOT NULL DEFAULT 'individual',
  `discount_type` varchar(32) NOT NULL DEFAULT 'percentage',
  `discount_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`discount_snapshot_json`)),
  `price_after_discount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `purchase_cost` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `margin_percent` decimal(8,2) NOT NULL DEFAULT 0.00,
  `margin_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `net_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `tax_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `tax_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `tax_mode` varchar(20) NOT NULL DEFAULT 'individual',
  `tax_rate_id` int(10) unsigned DEFAULT NULL,
  `tax_code` varchar(32) DEFAULT NULL,
  `gross_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `paid_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `settled_cost_net` decimal(19,2) NOT NULL DEFAULT 0.00,
  `comment` text DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_po_li_record` (`record_id`),
  KEY `idx_po_li_record_sort` (`record_id`, `sort_order`, `id`),
  KEY `idx_po_li_item` (`item_type`, `item_id`),
  KEY `idx_po_li_uuid` (`line_uuid`),
  CONSTRAINT `fk_t2_po_li_record`
    FOREIGN KEY (`record_id`) REFERENCES `t2_mod_purchase_orders_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
