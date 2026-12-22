-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/InvoicePayments - Database Schema & M:M Pivots (#74)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_invoice_payments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `payment_number` varchar(64) NOT NULL,
  `title` varchar(255) NOT NULL DEFAULT '',
  `payment_direction` varchar(16) NOT NULL DEFAULT 'incoming' COMMENT 'incoming, outgoing, refund',
  `settlement_state` varchar(32) NOT NULL DEFAULT 'recorded'
    COMMENT 'recorded, partially_allocated, allocated, cancelled',
  `payment_method_code` varchar(16) NOT NULL DEFAULT '6' COMMENT 'FA(3) FormaPlatnosci 1..7 or other',
  `payment_method_custom` varchar(128) DEFAULT NULL,
  `payment_date` date NOT NULL,
  `amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocated_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `unallocated_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(16) NOT NULL DEFAULT '',
  `exchange_rate` decimal(18,6) NOT NULL DEFAULT 1.000000,
  `is_split_payment_mpp` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `mpp_vat_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `ksef_payment_id` varchar(20) DEFAULT NULL COMMENT 'FA(3) IPKSeF collective payment identifier (max 13..20 chars)',
  `bank_transaction_ref` varchar(128) DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `bank_account_id` int(10) unsigned DEFAULT NULL,
  `counterparty_iban` varchar(48) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_ipay_number` (`payment_number`),
  KEY `idx_c_ipay_date_dir` (`payment_date` DESC, `payment_direction`),
  KEY `idx_c_ipay_company` (`company_id`, `payment_date` DESC),
  KEY `idx_c_ipay_supplier` (`supplier_id`, `payment_date` DESC),
  KEY `idx_c_ipay_ksef_pid` (`ksef_payment_id`),
  KEY `fk_c_ipay_created_by` (`created_by`),
  KEY `fk_c_ipay_owner` (`owner`),
  CONSTRAINT `fk_c_ipay_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_c_ipay_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- M:M Allocation Pivot 1: Sales Invoices (#70) <-> Payments (#74)
CREATE TABLE IF NOT EXISTS `c_rel_invoices_payments_records` (
  `invoice_id` int(10) unsigned NOT NULL,
  `payment_id` int(10) unsigned NOT NULL,
  `allocated_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocation_date` date DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`invoice_id`, `payment_id`),
  KEY `idx_rel_inv_pay_payment` (`payment_id`, `invoice_id`),
  CONSTRAINT `fk_rel_inv_pay_inv` FOREIGN KEY (`invoice_id`)
    REFERENCES `c_mod_invoices_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_inv_pay_pay` FOREIGN KEY (`payment_id`)
    REFERENCES `c_mod_invoice_payments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- M:M Allocation Pivot 2: Cost Invoices (#72) <-> Payments (#74)
CREATE TABLE IF NOT EXISTS `c_rel_cost_invoices_payments_records` (
  `cost_invoice_id` int(10) unsigned NOT NULL,
  `payment_id` int(10) unsigned NOT NULL,
  `allocated_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocation_date` date DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`cost_invoice_id`, `payment_id`),
  KEY `idx_rel_cinv_pay_payment` (`payment_id`, `cost_invoice_id`),
  CONSTRAINT `fk_rel_cinv_pay_cinv` FOREIGN KEY (`cost_invoice_id`)
    REFERENCES `c_mod_cost_invoices_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_cinv_pay_pay` FOREIGN KEY (`payment_id`)
    REFERENCES `c_mod_invoice_payments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- M:M Allocation Pivot 3: Proforma Invoices (#73) <-> Payments (#74)
CREATE TABLE IF NOT EXISTS `c_rel_proformas_payments_records` (
  `proforma_id` int(10) unsigned NOT NULL,
  `payment_id` int(10) unsigned NOT NULL,
  `allocated_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocation_date` date DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`proforma_id`, `payment_id`),
  KEY `idx_rel_pro_pay_payment` (`payment_id`, `proforma_id`),
  CONSTRAINT `fk_rel_pro_pay_pro` FOREIGN KEY (`proforma_id`)
    REFERENCES `c_mod_proforma_invoices_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_pro_pay_pay` FOREIGN KEY (`payment_id`)
    REFERENCES `c_mod_invoice_payments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- M:M Allocation Pivot 4: Orders (#69) <-> Payments (#74)
CREATE TABLE IF NOT EXISTS `c_rel_orders_payments_records` (
  `order_id` int(10) unsigned NOT NULL,
  `payment_id` int(10) unsigned NOT NULL,
  `allocated_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocation_date` date DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`order_id`, `payment_id`),
  KEY `idx_rel_ord_pay_payment` (`payment_id`, `order_id`),
  CONSTRAINT `fk_rel_ord_pay_ord` FOREIGN KEY (`order_id`)
    REFERENCES `c_mod_orders_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_ord_pay_pay` FOREIGN KEY (`payment_id`)
    REFERENCES `c_mod_invoice_payments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Line Payment Allocations: Payments (#74) -> Document Line Items (#70, #72, #73, #69)
CREATE TABLE IF NOT EXISTS `c_rel_payment_line_allocations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` int(10) unsigned NOT NULL,
  `target_module` varchar(32) NOT NULL COMMENT 'invoices, cost_invoices, proforma_invoices, orders',
  `target_record_id` int(10) unsigned NOT NULL,
  `target_line_id` int(10) unsigned NOT NULL,
  `line_uuid` varchar(50) NOT NULL DEFAULT '',
  `allocated_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `allocation_date` date DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pay_line_alloc` (`payment_id`, `target_module`, `target_line_id`),
  KEY `idx_pay_line_target` (`target_module`, `target_record_id`, `target_line_id`),
  KEY `idx_pay_line_uuid` (`line_uuid`),
  CONSTRAINT `fk_pay_line_alloc_pay` FOREIGN KEY (`payment_id`)
    REFERENCES `c_mod_invoice_payments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_invoice_payments_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ipay_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_ipay_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_ipay_co_user` (`user_id`,`record_id`),
  KEY `idx_ipay_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_ipay_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_invoice_payments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_invoice_payments_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_c_ipay_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_c_ipay_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_c_ipay_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_invoice_payments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
