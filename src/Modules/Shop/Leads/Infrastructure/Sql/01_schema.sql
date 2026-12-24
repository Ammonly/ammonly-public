-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Leads - Storefront B2B Lead & Partner Submissions (144)
-- Table prefix: s_ (standalone Shop table; cross-tier sync managed by Panel)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `s_mod_lead_submissions_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_uuid` VARCHAR(36) NOT NULL DEFAULT '',
  `form_key` VARCHAR(64) NOT NULL DEFAULT 'partner_application',
  `lead_type` VARCHAR(32) NOT NULL DEFAULT 'partner',
  `campaign_public_name` VARCHAR(191) DEFAULT NULL,
  `company_name` VARCHAR(191) NOT NULL,
  `full_name` VARCHAR(191) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `phone` VARCHAR(64) NOT NULL,
  `message` TEXT DEFAULT NULL,
  `locale` VARCHAR(12) NOT NULL DEFAULT 'en',
  `source_url` VARCHAR(500) DEFAULT NULL,
  `newsletter_opt_in` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `privacy_accepted_at` DATETIME(6) DEFAULT NULL,
  `sync_status` VARCHAR(32) NOT NULL DEFAULT 'pending',
  `crm_synced_at` DATETIME(6) DEFAULT NULL,
  `is_pinned` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `is_ephemeral` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `ephemeral_expires_at` DATETIME DEFAULT NULL,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1
    COMMENT '0=Blocked, 1=Available, 2=Archived, 3=Deleted',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
  `owner` INT UNSIGNED NOT NULL DEFAULT 1,
  `shared_with` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`shared_with` IS NULL OR json_valid(`shared_with`)),
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_sled_event_uuid` (`event_uuid`),
  KEY `idx_sled_sync_acc_created` (`sync_status`, `special_access`, `created_at`, `id`),
  KEY `idx_sled_email_acc` (`email`, `special_access`),
  KEY `idx_sled_form_type` (`form_key`, `lead_type`, `special_access`),
  KEY `idx_sled_owner_acc` (`owner`, `special_access`, `created_at`, `id`),
  KEY `idx_sled_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_s_mod_lead_submissions_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_lead_submissions_records_co_owners` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `record_id` INT UNSIGNED NOT NULL,
  `owner_type` ENUM('user','structure') NOT NULL DEFAULT 'user',
  `user_id` INT UNSIGNED DEFAULT NULL,
  `structure_id` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sled_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_sled_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_sled_co_user` (`user_id`, `record_id`),
  KEY `idx_sled_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_sled_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `s_mod_lead_submissions_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
