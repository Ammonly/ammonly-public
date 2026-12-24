-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Inquiries - Database Schema (Module 102)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_inquiries_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `inquiry_number` varchar(60) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `inquiry_status` varchar(40) NOT NULL DEFAULT 'new',
  `inquiry_source` varchar(40) NOT NULL DEFAULT 'shop_pdp',
  `inquiry_priority` varchar(30) NOT NULL DEFAULT 'medium',
  `contact_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `partner_id` int(10) unsigned DEFAULT NULL,
  `campaign_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `opportunity_id` int(10) unsigned DEFAULT NULL,
  `shop_inquiry_id` int(10) unsigned DEFAULT NULL,
  `requester_first_name` varchar(100) DEFAULT NULL,
  `requester_last_name` varchar(100) DEFAULT NULL,
  `requester_email` varchar(255) DEFAULT NULL,
  `requester_phone` varchar(50) DEFAULT NULL,
  `question_body` text NOT NULL,
  `public_answer` text DEFAULT NULL,
  `is_public_faq` tinyint(1) NOT NULL DEFAULT 0,
  `first_response_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `tags` text DEFAULT NULL,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`shared_with` IS NULL OR json_valid(`shared_with`)),
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `status` varchar(40) NOT NULL DEFAULT 'active',
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `owner_type` varchar(20) NOT NULL DEFAULT 'user',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `is_locked` tinyint(1) NOT NULL DEFAULT 0,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_inq_number` (`inquiry_number`),
  KEY `idx_inq_status` (`inquiry_status`),
  KEY `idx_inq_contact` (`contact_id`),
  KEY `idx_inq_company` (`company_id`),
  KEY `idx_inq_partner` (`partner_id`),
  KEY `idx_inq_campaign` (`campaign_id`),
  KEY `idx_inq_product` (`product_id`),
  KEY `idx_inq_service` (`service_id`),
  KEY `idx_inq_opportunity` (`opportunity_id`),
  KEY `idx_inq_shop_id` (`shop_inquiry_id`),
  KEY `idx_inq_email` (`requester_email`),
  KEY `idx_inq_owner` (`owner`, `special_access`),
  KEY `idx_c_mod_inquiries_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_inquiries_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_inq_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_inq_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_inq_co_user` (`user_id`, `record_id`),
  KEY `idx_inq_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_inq_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_inquiries_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_inquiry_messages_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `inquiry_id` int(10) unsigned NOT NULL,
  `sender_type` varchar(20) NOT NULL DEFAULT 'customer',
  `sender_name` varchar(150) NOT NULL DEFAULT '',
  `sender_user_id` int(10) unsigned DEFAULT NULL,
  `message` text NOT NULL,
  `is_internal` tinyint(1) NOT NULL DEFAULT 0,
  `is_read_by_customer` tinyint(1) NOT NULL DEFAULT 0,
  `shop_message_id` int(10) unsigned DEFAULT NULL,
  `sync_uuid` char(36) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_inq_msg_sync` (`sync_uuid`),
  KEY `idx_inq_msg_parent` (`inquiry_id`, `created_at`),
  KEY `idx_inq_msg_shop` (`shop_message_id`),
  CONSTRAINT `fk_inq_msg_inquiry` FOREIGN KEY (`inquiry_id`)
    REFERENCES `c_mod_inquiries_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
