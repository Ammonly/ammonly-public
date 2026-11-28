-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Customer - Unified Portal Tickets & Conversation Mirror
-- Table prefix: s_ (Strictly isolated; bridged to CRM #50 via Core/Sync)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `s_mod_tickets_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_no` varchar(64) NOT NULL,
  `crm_ticket_id` int(10) unsigned DEFAULT NULL,
  `helpdesk_ticket_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `crm_company_id` int(10) unsigned DEFAULT NULL,
  `requester_name` varchar(150) NOT NULL DEFAULT '',
  `requester_email` varchar(191) NOT NULL DEFAULT '',
  `requester_phone` varchar(32) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `category` varchar(32) NOT NULL DEFAULT 'other'
    COMMENT 'return, complaint, order_support, technical, billing, other',
  `ticket_type` varchar(64) NOT NULL DEFAULT 'service_request',
  `ticket_status` varchar(32) NOT NULL DEFAULT 'verification',
  `priority` varchar(32) NOT NULL DEFAULT 'p3_medium',
  `channel` varchar(32) NOT NULL DEFAULT 'portal',
  `order_id` int(10) unsigned DEFAULT NULL,
  `crm_order_id` int(10) unsigned DEFAULT NULL,
  `order_number` varchar(64) DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `crm_contract_id` int(10) unsigned DEFAULT NULL,
  `sold_item_id` int(10) unsigned DEFAULT NULL,
  `crm_sold_item_id` int(10) unsigned DEFAULT NULL,
  `preferred_resolution` varchar(32) DEFAULT NULL
    COMMENT 'refund, replacement, repair, price_reduction, ewallet_bonus',
  `refund_iban` varchar(42) DEFAULT NULL,
  `items_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`items_json`)),
  `attachments_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attachments_json`)),
  `sla_status` varchar(32) NOT NULL DEFAULT 'within_sla',
  `sla_is_paused` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `first_response_due` datetime DEFAULT NULL,
  `resolution_due` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolution_code` varchar(64) DEFAULT NULL,
  `resolution_comment` text DEFAULT NULL,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `is_synced` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_ticket_no` (`ticket_no`),
  UNIQUE KEY `uk_shop_ticket_crm_id` (`crm_ticket_id`),
  KEY `idx_shop_tickets_customer` (`special_access`, `customer_id`, `created_at` DESC),
  KEY `idx_shop_tickets_email` (`special_access`, `requester_email`, `created_at` DESC),
  KEY `idx_shop_tickets_company` (`special_access`, `company_id`, `crm_company_id`, `created_at` DESC),
  KEY `idx_shop_tickets_category_status` (`special_access`, `category`, `ticket_status`, `created_at` DESC),
  KEY `idx_shop_tickets_unsynced` (`is_synced`, `special_access`, `id`),
  KEY `idx_shop_tickets_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_ticket_comments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int(10) unsigned NOT NULL,
  `crm_comment_id` int(10) unsigned DEFAULT NULL,
  `content` longtext NOT NULL,
  `author_display_name` varchar(128) NOT NULL DEFAULT 'Customer',
  `author_origin_type` varchar(32) NOT NULL DEFAULT 'shop_customer',
  `attachments_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attachments_json`)),
  `is_synced` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_tck_comment_crm` (`crm_comment_id`),
  KEY `idx_shop_tck_comments_thread` (`ticket_id`, `special_access`, `created_at`, `id`),
  KEY `idx_shop_tck_comments_unsynced` (`is_synced`, `special_access`, `id`),
  CONSTRAINT `fk_shop_tck_comments_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `s_mod_tickets_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
