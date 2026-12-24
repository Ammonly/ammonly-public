-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Comments - Schema
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_comments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'Self-reference for nested reply threading',
  `content` longtext NOT NULL COMMENT 'Comment message text with @mentions and #records',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `is_verified` tinyint(1) NOT NULL DEFAULT 0,
  `verification_status` varchar(32) DEFAULT NULL,
  `verification_comment` text DEFAULT NULL,
  `verified_by` int(10) unsigned DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `target_module` varchar(64) NOT NULL COMMENT 'Context module where comment was directly posted',
  `target_record_id` int(10) unsigned NOT NULL COMMENT 'Context record primary key ID',
  `related_party_ref` varchar(64) DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `partner_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `process_ref` varchar(64) DEFAULT NULL,
  `project_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `opportunity_id` int(10) unsigned DEFAULT NULL,
  `subprocess_ref` varchar(64) DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `task_id` int(10) unsigned DEFAULT NULL,
  `stage_id` int(10) unsigned DEFAULT NULL,
  `format` varchar(16) NOT NULL DEFAULT 'markdown',
  `mentions` json DEFAULT NULL,
  `attachments` json DEFAULT NULL,
  `author_display_name` varchar(128) DEFAULT NULL COMMENT 'Translated author name for cross-tier synced comments',
  `author_origin_type` varchar(32) NOT NULL DEFAULT 'native' COMMENT 'native, crm_user, helpdesk_contact',
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=Synchronize comment to CRM, 0=Helpdesk only',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'Author of the comment message',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_h_comments_parent` (`parent_id`),
  KEY `idx_h_comments_target` (`target_module`,`target_record_id`,`created_at` DESC),
  KEY `idx_h_comments_pinned` (`is_pinned`),
  KEY `idx_h_comments_company` (`company_id`),
  KEY `idx_h_comments_contract` (`contract_id`),
  KEY `idx_h_comments_ticket` (`ticket_id`),
  KEY `idx_h_comments_owner` (`owner`),
  CONSTRAINT `fk_h_comments_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `h_mod_comments_records` (`id`) ON DELETE SET NULL,
  KEY `idx_h_mod_comments_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_comment_attachments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `comment_id` int(10) unsigned NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` int(10) unsigned NOT NULL,
  `file_extension` varchar(32) NOT NULL,
  `mime_type` varchar(128) NOT NULL,
  `token` varchar(64) NOT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_comment_attachment_token` (`token`),
  KEY `idx_h_comment_attachments_comment` (`comment_id`),
  CONSTRAINT `fk_h_comment_attachments_comment`
    FOREIGN KEY (`comment_id`) REFERENCES `h_mod_comments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_comments_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_cmm_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_h_cmm_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_h_cmm_co_user` (`user_id`),
  KEY `idx_h_cmm_co_structure` (`structure_id`),
  CONSTRAINT `fk_h_cmm_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `h_mod_comments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_comments_records_mentions` (
  `comment_id` int(10) unsigned NOT NULL,
  `target_module` varchar(64) NOT NULL,
  `target_record_id` int(10) unsigned NOT NULL,
  `mention_token` varchar(191) NOT NULL DEFAULT '',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`comment_id`,`target_module`,`target_record_id`),
  KEY `idx_h_cmm_rec_mentions_target` (`target_module`,`target_record_id`,`comment_id`),
  CONSTRAINT `fk_h_cmm_rec_mentions_comment`
    FOREIGN KEY (`comment_id`) REFERENCES `h_mod_comments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
