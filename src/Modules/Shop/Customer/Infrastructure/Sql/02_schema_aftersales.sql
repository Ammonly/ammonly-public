-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Customer - Aftersales Schema (Complaints & Returns)
-- Table prefix: s_
-- ============================================================================

-- Table: s_mod_complaints_records (RMA product defect submissions bridged to CRM/Helpdesk Tickets)
CREATE TABLE IF NOT EXISTS `s_mod_complaints_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `complaint_number` varchar(64) NOT NULL,
  `order_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `crm_ticket_id` int(10) unsigned DEFAULT NULL,
  `helpdesk_ticket_id` int(10) unsigned DEFAULT NULL,
  `ticket_no` varchar(64) DEFAULT NULL,
  `contact_person` varchar(128) NOT NULL DEFAULT '',
  `contact_email` varchar(191) NOT NULL DEFAULT '',
  `contact_phone` varchar(32) DEFAULT NULL,
  `status` enum('new','in_verification','accepted','rejected','closed') NOT NULL DEFAULT 'new',
  `resolution_type` enum('repair','replacement','price_reduction','refund') NOT NULL DEFAULT 'repair',
  `defect_description` text NOT NULL,
  `attachments_json` text DEFAULT NULL,
  `internal_notes` text DEFAULT NULL,
  `assigned_user_id` int(10) unsigned DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_complaint_number` (`complaint_number`),
  KEY `idx_complaint_order` (`order_id`),
  KEY `idx_complaint_cust` (`customer_id`),
  KEY `idx_complaint_crm_ticket` (`crm_ticket_id`),
  KEY `idx_complaint_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_complaint_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_complaint_items_records (Items covered under RMA defect submission)
CREATE TABLE IF NOT EXISTS `s_mod_complaint_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `complaint_id` int(10) unsigned NOT NULL,
  `order_item_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `product_name` varchar(255) NOT NULL DEFAULT '',
  `sku` varchar(64) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `serial_number` varchar(128) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_complaint_items_parent` (`complaint_id`),
  KEY `idx_complaint_items_order_item` (`order_item_id`),
  CONSTRAINT `fk_complaint_items_parent` FOREIGN KEY (`complaint_id`)
    REFERENCES `s_mod_complaints_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_returns_records (14-day consumer contract withdrawals)
CREATE TABLE IF NOT EXISTS `s_mod_returns_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `return_number` varchar(64) NOT NULL,
  `order_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `crm_ticket_id` int(10) unsigned DEFAULT NULL,
  `ticket_no` varchar(64) DEFAULT NULL,
  `guest_email` varchar(191) DEFAULT NULL,
  `access_token_hash` varchar(64) DEFAULT NULL,
  `status` enum('draft','submitted','package_in_transit','received','refunded','rejected') NOT NULL DEFAULT 'submitted',
  `refund_payout_method` enum('iban','ewallet_bonus') NOT NULL DEFAULT 'iban',
  `iban` varchar(34) DEFAULT NULL,
  `bank_name` varchar(64) DEFAULT NULL,
  `account_holder` varchar(128) DEFAULT NULL,
  `return_reason` varchar(255) DEFAULT NULL,
  `total_refund_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `warehouse_notes` text DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `received_at` datetime DEFAULT NULL,
  `refunded_at` datetime DEFAULT NULL,
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_return_number` (`return_number`),
  KEY `idx_return_order` (`order_id`),
  KEY `idx_return_cust` (`customer_id`),
  KEY `idx_return_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_return_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_return_items_records (Line items being returned)
CREATE TABLE IF NOT EXISTS `s_mod_return_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `return_id` int(10) unsigned NOT NULL,
  `order_item_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `product_name` varchar(255) NOT NULL DEFAULT '',
  `sku` varchar(64) DEFAULT NULL,
  `unit_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `refund_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_return_items_parent` (`return_id`),
  KEY `idx_return_items_order_item` (`order_item_id`),
  CONSTRAINT `fk_return_items_parent` FOREIGN KEY (`return_id`)
    REFERENCES `s_mod_returns_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
