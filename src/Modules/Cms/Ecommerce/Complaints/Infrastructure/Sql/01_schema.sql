-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Complaints - Entities Schema (Module 138)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_complaints_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `complaint_number` varchar(64) NOT NULL,
  `order_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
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
  KEY `idx_complaint_ticket_no` (`ticket_no`),
  KEY `idx_complaint_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_complaint_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_complaint_items_records` (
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
    REFERENCES `t3_mod_complaints_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_complaint_comments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `complaint_id` int(10) unsigned NOT NULL,
  `content` text NOT NULL,
  `author_display_name` varchar(150) NOT NULL DEFAULT 'Customer',
  `author_origin_type` varchar(64) NOT NULL DEFAULT 'cms_customer',
  `attachments_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attachments_json`)),
  `is_synced` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_cms_comp_comments_parent` (`complaint_id`, `special_access`),
  CONSTRAINT `fk_cms_comp_comments_parent` FOREIGN KEY (`complaint_id`)
    REFERENCES `t3_mod_complaints_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
