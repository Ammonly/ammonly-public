-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Invoices - Multi-Tier Fiscal & KSeF FA(3) Schema
-- ============================================================================

-- 1. CRM Sales Invoices (#70: c_mod_invoices_records)
CREATE TABLE IF NOT EXISTS `c_mod_invoices_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_number` varchar(64) NOT NULL,
  `subject` varchar(255) NOT NULL DEFAULT '',
  `invoice_kind` varchar(16) NOT NULL DEFAULT 'VAT' COMMENT 'VAT, ZAL, ROZ, UPR, KOR, KOR_ZAL, KOR_ROZ, PROFORMA',
  `invoice_status` varchar(32) NOT NULL DEFAULT 'draft'
    COMMENT 'draft, verification, pending_approval, accepted, cancelled',
  `buyer_entity_type` varchar(16) NOT NULL DEFAULT 'company' COMMENT 'company (COMP) or person (PERS named invoice)',
  `calculation_basis` varchar(16) NOT NULL DEFAULT 'net' COMMENT 'net (P_9A) or gross (P_9B)',
  `structure_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `corrected_invoice_id` int(10) unsigned DEFAULT NULL,
  `issue_date` date NOT NULL COMMENT 'FA(3) P_1',
  `issue_place` varchar(128) DEFAULT NULL COMMENT 'FA(3) P_1M',
  `sale_date` date DEFAULT NULL COMMENT 'FA(3) P_6',
  `period_from` date DEFAULT NULL COMMENT 'FA(3) OkresFa P_6_Od',
  `period_to` date DEFAULT NULL COMMENT 'FA(3) OkresFa P_6_Do',
  `payment_due_date` date DEFAULT NULL,
  `paid_date` date DEFAULT NULL,
  `payment_method_code` varchar(16) NOT NULL DEFAULT '6' COMMENT 'FA(3) FormaPlatnosci 1..7',
  `payment_status` varchar(32) NOT NULL DEFAULT 'unpaid' COMMENT 'unpaid, partial, paid, overdue, refunded',
  `bank_account_iban` varchar(48) DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT 'PLN',
  `currency_id` int(10) unsigned NOT NULL DEFAULT 1,
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000 COMMENT 'FA(3) KursWalutyZ',
  `currency_rate_date` date DEFAULT NULL,
  `currency_table_no` varchar(64) DEFAULT NULL,
  `subtotal` decimal(19,2) NOT NULL DEFAULT 0.00,
  `discount_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `tax_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `tax_total_pln` decimal(19,2) NOT NULL DEFAULT 0.00 COMMENT 'FA(3) P_14_*W VAT converted to PLN',
  `grand_total` decimal(19,2) NOT NULL DEFAULT 0.00 COMMENT 'FA(3) P_15',
  `paid_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `remaining_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `advance_deducted_gross` decimal(19,2) NOT NULL DEFAULT 0.00,
  `is_cash_method_p16` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `is_self_billing_p17` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `is_reverse_charge_p18` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `is_split_payment_p18a` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `is_tax_exempt_p19` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `tax_exemption_legal_basis` varchar(255) DEFAULT NULL,
  `margin_procedure` varchar(32) NOT NULL DEFAULT 'none'
    COMMENT 'none, tourism, used_goods, art_works, antiques',
  `correction_reason` varchar(255) DEFAULT NULL,
  `correction_type` tinyint(1) unsigned DEFAULT NULL COMMENT 'FA(3) TypKorekty: 1, 2, 3',
  `seller_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`seller_snapshot_json`)),
  `buyer_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`buyer_snapshot_json`)),
  `third_parties_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`third_parties_json`)),
  `corrected_invoices_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`corrected_invoices_json`)),
  `tax_buckets_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`tax_buckets_json`)),
  `settlement_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`settlement_json`)),
  `additional_descriptions_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`additional_descriptions_json`)),
  `structured_attachment_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`structured_attachment_json`)),
  `footer_notes` text DEFAULT NULL,
  `ksef_issue_mode` varchar(32) NOT NULL DEFAULT 'outside_ksef'
    COMMENT 'online, offline24, offline_unavailable, emergency, outside_ksef',
  `ksef_sync_status` varchar(32) NOT NULL DEFAULT 'not_applicable'
    COMMENT 'not_applicable, pending, queued, processing, accepted, rejected, offline_pending',
  `ksef_number` varchar(40) DEFAULT NULL,
  `ksef_session_ref` varchar(64) DEFAULT NULL,
  `ksef_invoice_ref` varchar(64) DEFAULT NULL,
  `ksef_upo_ref` varchar(64) DEFAULT NULL,
  `ksef_xml_sha256` varchar(64) DEFAULT NULL,
  `ksef_qr_verification_url` varchar(512) DEFAULT NULL,
  `ksef_qr_certificate_url` varchar(768) DEFAULT NULL,
  `ksef_accepted_at` datetime(6) DEFAULT NULL,
  `accepted_at` datetime(6) DEFAULT NULL,
  `accepted_by` int(10) unsigned DEFAULT NULL,
  `is_immutable` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_inv_number` (`invoice_number`),
  UNIQUE KEY `uk_c_inv_ksef_number` (`ksef_number`),
  KEY `idx_c_inv_status_issue` (`invoice_status`, `issue_date` DESC),
  KEY `idx_c_inv_kind_buyer` (`invoice_kind`, `buyer_entity_type`),
  KEY `idx_c_inv_company` (`company_id`, `issue_date` DESC),
  KEY `idx_c_inv_contact` (`contact_id`, `issue_date` DESC),
  KEY `idx_c_inv_order` (`order_id`),
  KEY `idx_c_inv_contract` (`contract_id`),
  KEY `idx_c_inv_corrected` (`corrected_invoice_id`),
  KEY `idx_c_inv_ksef_status` (`ksef_sync_status`, `issue_date`),
  KEY `idx_c_inv_shared_accepted` (`is_shared`, `invoice_status`, `special_access`),
  KEY `fk_c_inv_created_by` (`created_by`),
  KEY `fk_c_inv_owner` (`owner`),
  CONSTRAINT `fk_c_inv_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_c_inv_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. CRM Invoice Line Items (c_mod_invoices_inventory)
CREATE TABLE IF NOT EXISTS `c_mod_invoices_inventory` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `item_id` int(10) unsigned DEFAULT NULL,
  `group_name` varchar(128) DEFAULT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `item_name` varchar(512) NOT NULL DEFAULT '' COMMENT 'FA(3) P_7 max 512 chars',
  `line_uuid` varchar(50) DEFAULT NULL COMMENT 'FA(3) UU_ID persistent line identifier',
  `pkwiu` varchar(32) DEFAULT NULL,
  `cn_code` varchar(32) DEFAULT NULL,
  `gtin_ean` varchar(32) DEFAULT NULL,
  `gtu_code` varchar(16) DEFAULT NULL COMMENT 'GTU_01..GTU_13',
  `procedure_codes_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`procedure_codes_json`)),
  `supply_date_p6a` date DEFAULT NULL COMMENT 'FA(3) P_6A per-line delivery date',
  `calculation_basis` varchar(16) NOT NULL DEFAULT 'net' COMMENT 'net or gross',
  `is_before_correction` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT 'FA(3) StanPrzed: 1=before, 0=after',
  `currency` varchar(10) NOT NULL DEFAULT 'PLN',
  `exchange_rate` decimal(18,8) NOT NULL DEFAULT 1.00000000,
  `currency_rate_date` date DEFAULT NULL,
  `currency_table_no` varchar(64) DEFAULT NULL,
  `unit` varchar(32) NOT NULL DEFAULT 'pcs',
  `quantity_format` varchar(32) NOT NULL DEFAULT 'decimal_2',
  `quantity` decimal(18,4) NOT NULL DEFAULT 1.0000,
  `unit_price` decimal(28,8) NOT NULL DEFAULT 0.00000000 COMMENT 'FA(3) P_9A unit net price',
  `unit_price_gross` decimal(28,8) NOT NULL DEFAULT 0.00000000 COMMENT 'FA(3) P_9B unit gross price',
  `net_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000 COMMENT 'FA(3) P_11',
  `discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000 COMMENT 'FA(3) P_10',
  `discount_mode` varchar(20) NOT NULL DEFAULT 'individual',
  `discount_type` varchar(32) NOT NULL DEFAULT 'percentage',
  `discount_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`discount_snapshot_json`)),
  `price_after_discount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `purchase_cost` decimal(28,8) NOT NULL DEFAULT 0.00000000 COMMENT 'Acquisition cost for PMarzy margin invoices',
  `margin_percent` decimal(8,2) NOT NULL DEFAULT 0.00,
  `margin_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `tax_percent` decimal(5,2) NOT NULL DEFAULT 23.00,
  `tax_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000 COMMENT 'FA(3) P_11Vat',
  `tax_mode` varchar(20) NOT NULL DEFAULT 'individual',
  `tax_rate_id` int(10) unsigned DEFAULT NULL,
  `tax_code` varchar(32) NOT NULL DEFAULT '23'
    COMMENT 'FA(3) P_12 rate code (23, 8, 5, 0 KR, 0 WDT, 0 EX, zw, oo, np I)',
  `gross_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000 COMMENT 'FA(3) P_11A',
  `comment` text DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_inv_line_record` (`record_id`, `sort_order`, `id`),
  KEY `idx_inv_line_item` (`item_id`),
  KEY `idx_inv_line_tax` (`tax_rate_id`),
  CONSTRAINT `fk_invoices_inv_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_invoices_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Frozen Canonical FA(3) XML & UPO Archive Vault (c_mod_invoice_ksef_documents)
CREATE TABLE IF NOT EXISTS `c_mod_invoice_ksef_documents` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `invoice_id` int(10) unsigned NOT NULL,
  `schema_version` varchar(32) NOT NULL DEFAULT 'FA (3) 1-0E',
  `fa3_xml` longtext NOT NULL,
  `xml_sha256_hex` char(64) NOT NULL,
  `xml_sha256_base64url` varchar(48) NOT NULL,
  `upo_xml` longtext DEFAULT NULL,
  `upo_sha256_hex` char(64) DEFAULT NULL,
  `offline_cert_serial` varchar(128) DEFAULT NULL,
  `offline_signature_base64url` varchar(512) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ksef_doc_invoice` (`invoice_id`),
  CONSTRAINT `fk_ksef_doc_invoice` FOREIGN KEY (`invoice_id`)
    REFERENCES `c_mod_invoices_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Advance Invoice Allocation Ledger (c_rel_invoice_advances: ZAL -> ROZ)
CREATE TABLE IF NOT EXISTS `c_rel_invoice_advances` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `settlement_invoice_id` int(10) unsigned NOT NULL,
  `advance_invoice_id` int(10) unsigned NOT NULL,
  `advance_invoice_number` varchar(64) NOT NULL,
  `advance_ksef_number` varchar(40) DEFAULT NULL,
  `allocated_net` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocated_tax` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocated_gross` decimal(19,2) NOT NULL DEFAULT 0.00,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_settlement_advance_pair` (`settlement_invoice_id`, `advance_invoice_id`),
  KEY `idx_advance_source` (`advance_invoice_id`),
  CONSTRAINT `fk_rel_settlement_inv` FOREIGN KEY (`settlement_invoice_id`)
    REFERENCES `c_mod_invoices_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_advance_inv` FOREIGN KEY (`advance_invoice_id`)
    REFERENCES `c_mod_invoices_records` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. CRM Purchase / Cost Invoices Registry (#72: c_mod_cost_invoices_records - KSeF Subject2)
CREATE TABLE IF NOT EXISTS `c_mod_cost_invoices_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `internal_number` varchar(64) NOT NULL,
  `invoice_number` varchar(64) NOT NULL,
  `ksef_number` varchar(40) DEFAULT NULL,
  `invoice_kind` varchar(16) NOT NULL DEFAULT 'VAT',
  `invoice_status` varchar(32) NOT NULL DEFAULT 'verification',
  `seller_nip` varchar(32) NOT NULL,
  `seller_name` varchar(255) NOT NULL,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `issue_date` date NOT NULL,
  `sale_date` date DEFAULT NULL,
  `received_at` datetime(6) DEFAULT NULL,
  `payment_due_date` date DEFAULT NULL,
  `payment_status` varchar(32) NOT NULL DEFAULT 'unpaid',
  `seller_iban` varchar(48) DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT 'PLN',
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `subtotal` decimal(19,2) NOT NULL DEFAULT 0.00,
  `tax_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `is_split_payment_p18a` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `fa3_xml` longtext DEFAULT NULL,
  `xml_sha256_hex` char(64) DEFAULT NULL,
  `parsed_parties_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`parsed_parties_json`)),
  `parsed_lines_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`parsed_lines_json`)),
  `description` text DEFAULT NULL,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cost_inv_internal` (`internal_number`),
  UNIQUE KEY `uk_cost_inv_ksef` (`ksef_number`),
  KEY `idx_cost_inv_seller_nip` (`seller_nip`, `issue_date` DESC),
  KEY `idx_cost_inv_supplier` (`supplier_id`, `issue_date` DESC),
  KEY `idx_cost_inv_status` (`invoice_status`, `payment_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Helpdesk Portal Shared Invoices Projection (#2070: h_mod_invoices_records)
CREATE TABLE IF NOT EXISTS `h_mod_invoices_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_invoice_id` int(10) unsigned DEFAULT NULL,
  `invoice_number` varchar(64) NOT NULL,
  `invoice_kind` varchar(16) NOT NULL DEFAULT 'VAT',
  `invoice_status` varchar(32) NOT NULL DEFAULT 'accepted',
  `buyer_entity_type` varchar(16) NOT NULL DEFAULT 'company',
  `company_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `issue_date` date NOT NULL,
  `sale_date` date DEFAULT NULL,
  `payment_due_date` date DEFAULT NULL,
  `payment_status` varchar(32) NOT NULL DEFAULT 'unpaid',
  `currency` varchar(16) NOT NULL DEFAULT 'PLN',
  `subtotal` decimal(19,2) NOT NULL DEFAULT 0.00,
  `tax_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `ksef_number` varchar(40) DEFAULT NULL,
  `ksef_qr_verification_url` varchar(512) DEFAULT NULL,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_inv_number` (`invoice_number`),
  KEY `idx_h_inv_company` (`company_id`, `issue_date` DESC),
  KEY `idx_h_inv_crm_id` (`crm_invoice_id`),
  KEY `idx_h_inv_scope` (`special_access`, `company_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Shop Storefront Customer Invoices Projection (#141: s_mod_invoices_records - Inactive by Default)
CREATE TABLE IF NOT EXISTS `s_mod_invoices_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_invoice_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `invoice_number` varchar(64) NOT NULL,
  `invoice_kind` varchar(16) NOT NULL DEFAULT 'VAT',
  `invoice_status` varchar(32) NOT NULL DEFAULT 'accepted',
  `buyer_entity_type` varchar(16) NOT NULL DEFAULT 'person',
  `issue_date` date NOT NULL,
  `payment_due_date` date DEFAULT NULL,
  `payment_status` varchar(32) NOT NULL DEFAULT 'paid',
  `currency` varchar(16) NOT NULL DEFAULT 'PLN',
  `subtotal` decimal(19,2) NOT NULL DEFAULT 0.00,
  `tax_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(19,2) NOT NULL DEFAULT 0.00,
  `ksef_number` varchar(40) DEFAULT NULL,
  `ksef_qr_verification_url` varchar(512) DEFAULT NULL,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_s_inv_number` (`invoice_number`),
  KEY `idx_s_inv_order` (`order_id`),
  KEY `idx_s_inv_company` (`company_id`, `issue_date` DESC),
  KEY `idx_s_inv_contact` (`contact_id`, `issue_date` DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_invoices_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_c_inv_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_c_inv_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_c_inv_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_invoices_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_cost_invoices_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_c_cinv_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_c_cinv_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_c_cinv_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_cost_invoices_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
