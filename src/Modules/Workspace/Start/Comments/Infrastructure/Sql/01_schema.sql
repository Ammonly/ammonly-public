-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Comments - Schema (Part 1)
-- ============================================================================

-- Table: t2_mod_comments_records
CREATE TABLE IF NOT EXISTS `t2_mod_comments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'Self-reference for nested reply threading',
  `content` longtext NOT NULL COMMENT 'Comment message text with @mentions and #records',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Pinned highlight flag',
  `is_verified` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Verified flag for future user portal exposure',
  `target_module` varchar(64) NOT NULL COMMENT 'Context module where comment was directly posted',
  `target_record_id` int(10) unsigned NOT NULL COMMENT 'Context record primary key ID',
  `related_party_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: companies:id, partners:id, contacts:id',
  `company_id` int(10) unsigned DEFAULT NULL,
  `partner_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `process_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: projects:id, contracts:id',
  `project_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `opportunity_id` int(10) unsigned DEFAULT NULL,
  `subprocess_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: tickets:id, project_tasks:id, stages:id',
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `task_id` int(10) unsigned DEFAULT NULL,
  `stage_id` int(10) unsigned DEFAULT NULL,
  `author_display_name` varchar(128) DEFAULT NULL COMMENT 'Translated author name for cross-tier synced comments',
  `author_origin_type` varchar(32) NOT NULL DEFAULT 'native' COMMENT 'native, crm_user, helpdesk_contact',
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1=Synchronize comment to Helpdesk, 0=Internal CRM only',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'Author of the comment message',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_comments_parent` (`parent_id`),
  KEY `idx_comments_target` (`target_module`,`target_record_id`,`created_at` DESC),
  KEY `idx_comments_pinned` (`is_pinned`),
  KEY `idx_comments_verified` (`is_verified`),
  KEY `idx_comments_company` (`company_id`),
  KEY `idx_comments_partner` (`partner_id`),
  KEY `idx_comments_contact` (`contact_id`),
  KEY `idx_comments_project` (`project_id`),
  KEY `idx_comments_contract` (`contract_id`),
  KEY `idx_comments_ticket` (`ticket_id`),
  KEY `idx_comments_task` (`task_id`),
  KEY `idx_comments_stage` (`stage_id`),
  KEY `idx_comments_owner` (`owner`),
  KEY `idx_comments_created_by` (`created_by`),
  KEY `idx_comments_opportunity` (`opportunity_id`),
  CONSTRAINT `fk_comments_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_comments_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_comments_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `t2_mod_comments_records` (`id`) ON DELETE SET NULL,
  KEY `idx_t2_mod_comments_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_mod_comment_attachments_records
CREATE TABLE IF NOT EXISTS `t2_mod_comment_attachments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `comment_id` int(10) unsigned NOT NULL,
  `file_name` varchar(255) NOT NULL COMMENT 'Original sanitized file name',
  `file_path` varchar(500) NOT NULL COMMENT 'Relative safe disk storage path',
  `file_size` int(10) unsigned NOT NULL COMMENT 'Size in bytes',
  `file_extension` varchar(32) NOT NULL COMMENT 'Lowercased extension',
  `mime_type` varchar(128) NOT NULL COMMENT 'Validated MIME content type',
  `token` varchar(64) NOT NULL COMMENT 'Secure random token for authorized download access',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_comment_attachment_token` (`token`),
  KEY `idx_comment_attachments_comment` (`comment_id`),
  KEY `idx_comment_attachments_created_by` (`created_by`),
  CONSTRAINT `fk_comment_attachments_comment`
    FOREIGN KEY (`comment_id`) REFERENCES `t2_mod_comments_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_comment_attachments_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_mod_comments_records_mentions (Reverse #record mention relations across modules)
CREATE TABLE IF NOT EXISTS `t2_mod_comments_records_mentions` (
  `comment_id` int(10) unsigned NOT NULL,
  `target_module` varchar(64) NOT NULL,
  `target_record_id` int(10) unsigned NOT NULL,
  `mention_token` varchar(191) NOT NULL DEFAULT '',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`comment_id`,`target_module`,`target_record_id`),
  KEY `idx_cmm_rec_mentions_target` (`target_module`,`target_record_id`,`comment_id`),
  CONSTRAINT `fk_cmm_rec_mentions_comment`
    FOREIGN KEY (`comment_id`) REFERENCES `t2_mod_comments_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views
