-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/ProformaInvoices - Database Schema (CRM Tier 3: #73)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t2_mod_proforma_invoices_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `proforma_number` varchar(64) NOT NULL,
  `subject` varchar(255) NOT NULL DEFAULT '',
  `proforma_status` varchar(32) NOT NULL DEFAULT 'draft'
    COMMENT 'draft, sent, accepted, converted, expired, cancelled',
  `buyer_entity_type` varchar(16) NOT NULL DEFAULT 'company',
  `calculation_basis` varchar(16) NOT NULL DEFAULT 'net',
  `structure_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `recipient_company_id` int(10) unsigned DEFAULT NULL,
  `payer_company_id` int(10) unsigned DEFAULT NULL,
  `opportunity_id` int(10) unsigned DEFAULT NULL,
  `quote_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `project_id` int(10) unsigned DEFAULT NULL,
  `seller_bank_account_id` int(10) unsigned DEFAULT NULL,
  `converted_invoice_id` int(10) unsigned DEFAULT NULL,
  `issue_date` date NOT NULL,
  `valid_until` date DEFAULT NULL,
  `payment_due_date` date DEFAULT NULL,
  `payment_method_code` varchar(16) NOT NULL DEFAULT '6',
  `payment_status` varchar(32) NOT NULL DEFAULT 'unpaid',
  `bank_account_iban` varchar(48) DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT '',
  `currency_id` int(10) unsigned NOT NULL DEFAULT 1,
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `subtotal` decimal(19,2) NOT NULL DEFAULT 0.00,
  `discount_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `tax_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `paid_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `remaining_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `seller_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`seller_snapshot_json`)),
  `buyer_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`buyer_snapshot_json`)),
  `recipient_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`recipient_snapshot_json`)),
  `payer_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`payer_snapshot_json`)),
  `footer_notes` text DEFAULT NULL,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t2_pro_number` (`proforma_number`),
  KEY `idx_t2_pro_status_issue` (`proforma_status`, `issue_date` DESC),
  KEY `idx_t2_pro_company` (`company_id`, `issue_date` DESC),
  KEY `idx_t2_pro_recipient` (`recipient_company_id`, `issue_date` DESC),
  KEY `idx_t2_pro_payer` (`payer_company_id`, `issue_date` DESC),
  KEY `idx_t2_pro_contact` (`contact_id`, `issue_date` DESC),
  KEY `idx_t2_pro_quote` (`quote_id`),
  KEY `idx_t2_pro_order` (`order_id`),
  KEY `idx_t2_pro_converted` (`converted_invoice_id`),
  KEY `fk_t2_pro_created_by` (`created_by`),
  KEY `fk_t2_pro_owner` (`owner`),
  CONSTRAINT `fk_t2_pro_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_t2_pro_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_proforma_invoices_line_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `item_id` int(10) unsigned DEFAULT NULL,
  `group_name` varchar(128) DEFAULT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `item_name` varchar(512) NOT NULL DEFAULT '',
  `sku` varchar(64) DEFAULT NULL,
  `line_uuid` varchar(50) DEFAULT NULL,
  `pkwiu` varchar(32) DEFAULT NULL,
  `cn_code` varchar(32) DEFAULT NULL,
  `pkob` varchar(32) DEFAULT NULL,
  `gtin_ean` varchar(32) DEFAULT NULL,
  `gtu_code` varchar(16) DEFAULT NULL,
  `procedure_code` varchar(32) DEFAULT NULL,
  `is_mpp_annex15` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `calculation_basis` varchar(16) NOT NULL DEFAULT 'net',
  `currency` varchar(10) NOT NULL DEFAULT '',
  `exchange_rate` decimal(18,8) NOT NULL DEFAULT 1.00000000,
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
  `tax_rate_id` int(10) unsigned DEFAULT NULL,
  `tax_code` varchar(32) NOT NULL DEFAULT '',
  `tax_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `gross_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `paid_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `payment_details_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`payment_details_json`)),
  `comment` text DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_pro_line_record` (`record_id`, `sort_order`, `id`),
  KEY `idx_pro_line_item` (`item_id`),
  CONSTRAINT `fk_proforma_inv_record` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_proforma_invoices_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_proforma_invoices_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pro_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_pro_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_pro_co_user` (`user_id`,`record_id`),
  KEY `idx_pro_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_pro_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_proforma_invoices_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_proforma_invoices_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_t2_pro_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_t2_pro_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_t2_pro_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_proforma_invoices_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
