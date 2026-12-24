-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Chat - Entities Schema
-- Table prefix: s_
-- ============================================================================

-- Table: s_mod_product_chats_records (Product inquiry conversation threads)
CREATE TABLE IF NOT EXISTS `s_mod_product_chats_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `inquiry_number` varchar(60) DEFAULT NULL,
  `thread_token` varchar(64) NOT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `customer_first_name` varchar(100) DEFAULT NULL,
  `customer_last_name` varchar(100) DEFAULT NULL,
  `customer_email` varchar(191) NOT NULL,
  `customer_name` varchar(128) NOT NULL,
  `customer_phone` varchar(50) DEFAULT NULL,
  `source` varchar(40) NOT NULL DEFAULT 'shop_pdp',
  `is_public_faq` tinyint(1) NOT NULL DEFAULT 0,
  `crm_inquiry_id` int(10) unsigned DEFAULT NULL,
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `subject` varchar(255) DEFAULT NULL,
  `status` enum('open','answered','closed') NOT NULL DEFAULT 'open',
  `assigned_user_id` int(10) unsigned DEFAULT NULL,
  `last_message_at` datetime NOT NULL DEFAULT current_timestamp(),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_thread_token` (`thread_token`),
  KEY `idx_chat_prod` (`product_id`),
  KEY `idx_chat_cust` (`customer_id`),
  KEY `idx_chat_status` (`status`),
  KEY `idx_chat_inq_no` (`inquiry_number`),
  KEY `idx_chat_crm` (`crm_inquiry_id`),
  KEY `idx_chat_contact` (`contact_id`),
  KEY `idx_chat_faq` (`is_public_faq`, `product_id`),
  KEY `idx_chat_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_s_mod_product_chats_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_product_chat_messages_records (Individual messages in inquiry thread)
CREATE TABLE IF NOT EXISTS `s_mod_product_chat_messages_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `chat_id` int(10) unsigned NOT NULL,
  `sender_type` enum('customer','agent') NOT NULL,
  `sender_name` varchar(128) NOT NULL,
  `sender_user_id` int(10) unsigned DEFAULT NULL,
  `message` text NOT NULL,
  `is_public_faq` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'If 1, surfaces on product page Q&A',
  `crm_message_id` int(10) unsigned DEFAULT NULL,
  `sync_uuid` char(36) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_chat_msg_sync` (`sync_uuid`),
  KEY `idx_chat_msg_parent` (`chat_id`, `created_at`),
  KEY `idx_chat_msg_public` (`is_public_faq`),
  KEY `idx_chat_msg_crm` (`crm_message_id`),
  CONSTRAINT `fk_chat_msg_parent` FOREIGN KEY (`chat_id`)
    REFERENCES `s_mod_product_chats_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_public_product_faq_records (PII-free public product Q&A projection populated via Panel)
CREATE TABLE IF NOT EXISTS `s_mod_public_product_faq_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_inquiry_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `crm_product_id` int(10) unsigned DEFAULT NULL,
  `question` text NOT NULL,
  `answer` text NOT NULL,
  `author_initials` varchar(16) NOT NULL DEFAULT '',
  `language_code` varchar(12) NOT NULL DEFAULT '*',
  `answered_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_s_pub_faq_crm_inq` (`crm_inquiry_id`),
  KEY `idx_s_pub_faq_prod` (`special_access`, `product_id`, `answered_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
