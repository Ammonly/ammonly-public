-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t2_mod_warehouse_returns_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `document_number` varchar(64) DEFAULT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `document_status` varchar(32) NOT NULL DEFAULT 'draft',
  `company_id` int(10) unsigned DEFAULT NULL,
  `warehouse_id` int(10) unsigned NOT NULL,
  `operation_date` date NOT NULL,
  `source_issue_ref` varchar(64) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_zw_doc_no` (`document_number`),
  KEY `idx_t2_zw_esr_list` (`special_access`, `document_status`, `operation_date` DESC, `id` DESC),
  KEY `idx_t2_zw_esr_wh` (`special_access`, `warehouse_id`, `document_status`, `operation_date` DESC),
  KEY `idx_t2_zw_company` (`company_id`),
  KEY `idx_t2_zw_source_issue` (`source_issue_ref`),
  KEY `idx_t2_zw_owner` (`owner`),
  KEY `idx_t2_zw_created_by` (`created_by`),
  KEY `idx_t2_mod_warehouse_returns_records_shared` (`is_shared`),
  CONSTRAINT `fk_t2_zw_warehouse` FOREIGN KEY (`warehouse_id`) REFERENCES `t2_mod_warehouses_records` (`id`),
  CONSTRAINT `fk_t2_zw_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_t2_zw_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_warehouse_returns_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_zw_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_t2_zw_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_t2_zw_co_user` (`user_id`,`record_id`),
  KEY `idx_t2_zw_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_t2_zw_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `t2_mod_warehouse_returns_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_warehouse_returns_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`, `field_key`),
  KEY `idx_t2_zw_rel_tgt` (`target_module_id`, `target_record_id`, `record_id`),
  KEY `idx_t2_zw_rel_fld` (`field_key`, `target_module_id`, `target_record_id`, `record_id`),
  CONSTRAINT `fk_t2_zw_rel_rec`
    FOREIGN KEY (`record_id`) REFERENCES `t2_mod_warehouse_returns_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_rel_warehouse_returns_contacts_records` (
  `warehouse_return_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`warehouse_return_id`, `contact_id`),
  KEY `idx_rel_zw_contact` (`contact_id`),
  CONSTRAINT `fk_t2_rel_zw_cnt_doc`
    FOREIGN KEY (`warehouse_return_id`) REFERENCES `t2_mod_warehouse_returns_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_warehouse_returns_line_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `item_id` int(10) unsigned DEFAULT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `item_name` varchar(255) NOT NULL DEFAULT '',
  `sku` varchar(64) DEFAULT NULL,
  `group_name` varchar(128) DEFAULT NULL,
  `unit` varchar(32) NOT NULL DEFAULT 'pcs',
  `quantity_format` varchar(32) NOT NULL DEFAULT 'decimal_2',
  `quantity` decimal(18,4) NOT NULL DEFAULT 1.0000,
  `comment` text DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_zw_li_record` (`record_id`),
  KEY `idx_zw_li_record_sort` (`record_id`, `sort_order`, `id`),
  KEY `idx_zw_li_item` (`item_type`, `item_id`),
  CONSTRAINT `fk_t2_zw_li_record`
    FOREIGN KEY (`record_id`) REFERENCES `t2_mod_warehouse_returns_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
