-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Tickets - Entities Schema (Module 142)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_tickets_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_no` varchar(64) NOT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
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
  `order_number` varchar(64) DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `sold_item_id` int(10) unsigned DEFAULT NULL,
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
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cms_ticket_no` (`ticket_no`),
  KEY `idx_cms_tickets_customer` (`special_access`, `customer_id`, `created_at` DESC),
  KEY `idx_cms_tickets_email` (`special_access`, `requester_email`, `created_at` DESC),
  KEY `idx_cms_tickets_company` (`special_access`, `company_id`, `created_at` DESC),
  KEY `idx_cms_tickets_category_status` (`special_access`, `category`, `ticket_status`, `created_at` DESC),
  KEY `idx_cms_tickets_unsynced` (`is_synced`, `special_access`, `id`),
  KEY `idx_cms_tickets_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_cms_tickets_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_ticket_comments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int(10) unsigned NOT NULL,
  `content` longtext NOT NULL,
  `author_display_name` varchar(128) NOT NULL DEFAULT 'Customer',
  `author_origin_type` varchar(32) NOT NULL DEFAULT 'cms_customer',
  `attachments_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attachments_json`)),
  `is_synced` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_cms_tck_comments_thread` (`ticket_id`, `special_access`, `created_at`, `id`),
  KEY `idx_cms_tck_comments_unsynced` (`is_synced`, `special_access`, `id`),
  CONSTRAINT `fk_cms_tck_comments_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `t3_mod_tickets_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_tickets_tags` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id`  INT UNSIGNED NOT NULL COMMENT 'FK to mod_tickets_records.id',
    `tag_id`     INT UNSIGNED NOT NULL COMMENT 'FK to core_tag_value_records.id',
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_cms_tickets_tags_record_tag` (`record_id`, `tag_id`),
    KEY `idx_cms_tickets_tags_tag_record`       (`tag_id`, `record_id`),
    KEY `idx_cms_tickets_tags_record_id`        (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
