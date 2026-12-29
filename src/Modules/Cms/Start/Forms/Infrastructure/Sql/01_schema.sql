-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Forms - Multi-Tier Intake, DOI Tokens & Daily Stats (146)
-- Zero cross-tier foreign keys; On-Demand Write-Only & Post-ACK eviction ready
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_form_submissions_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_uuid` CHAR(36) NOT NULL,
  `form_key` VARCHAR(96) NOT NULL DEFAULT 'default_form',
  `form_type` VARCHAR(32) NOT NULL DEFAULT 'custom',
  `page_id` INT UNSIGNED DEFAULT NULL,
  `contact_id` INT UNSIGNED DEFAULT NULL,
  `company_id` INT UNSIGNED DEFAULT NULL,
  `campaign_id` INT UNSIGNED DEFAULT NULL,
  `inquiry_id` INT UNSIGNED DEFAULT NULL,
  `ticket_id` INT UNSIGNED DEFAULT NULL,
  `campaign_public_name` VARCHAR(191) DEFAULT NULL,
  `target_module` VARCHAR(64) DEFAULT NULL,
  `target_record_id` INT UNSIGNED DEFAULT NULL,
  `company_name` VARCHAR(191) DEFAULT NULL,
  `first_name` VARCHAR(64) NOT NULL DEFAULT '',
  `last_name` VARCHAR(64) DEFAULT NULL,
  `email` VARCHAR(191) DEFAULT NULL,
  `phone` VARCHAR(64) DEFAULT NULL,
  `submission_status` VARCHAR(32) NOT NULL DEFAULT 'accepted',
  `requested_action` VARCHAR(32) NOT NULL DEFAULT 'submit',
  `error_reason` VARCHAR(64) DEFAULT NULL,
  `occurred_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(512) DEFAULT NULL,
  `source` VARCHAR(64) NOT NULL DEFAULT 'cms_form',
  `source_url` VARCHAR(512) DEFAULT NULL,
  `language_code` VARCHAR(12) NOT NULL DEFAULT 'en',
  `consent_version` VARCHAR(64) DEFAULT NULL,
  `consents_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`consents_json` IS NULL OR json_valid(`consents_json`)),
  `payload_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`payload_json` IS NULL OR json_valid(`payload_json`)),
  `context_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`context_json` IS NULL OR json_valid(`context_json`)),
  `contact_payload_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`contact_payload_json` IS NULL OR json_valid(`contact_payload_json`)),
  `raw_contact_payload_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`raw_contact_payload_json` IS NULL OR json_valid(`raw_contact_payload_json`)),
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
  UNIQUE KEY `uk_t3_forms_event_uuid` (`event_uuid`),
  KEY `idx_t3_forms_key_acc_occ` (`form_key`, `special_access`, `occurred_at`, `id`),
  KEY `idx_t3_forms_email_cmp_acc_occ` (`email`, `campaign_public_name`, `special_access`, `occurred_at`, `id`),
  KEY `idx_t3_forms_owner_acc_occ` (`owner`, `special_access`, `occurred_at`, `id`),
  KEY `idx_t3_forms_status_acc_occ` (`submission_status`, `special_access`, `occurred_at`),
  KEY `idx_t3_forms_updated_at` (`updated_at`),
  KEY `idx_t3_forms_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_t3_mod_form_submissions_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_form_submissions_records_co_owners` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `record_id` INT UNSIGNED NOT NULL,
  `owner_type` ENUM('user','structure') NOT NULL DEFAULT 'user',
  `user_id` INT UNSIGNED DEFAULT NULL,
  `structure_id` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sfrm_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_sfrm_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_sfrm_co_user` (`user_id`, `record_id`),
  KEY `idx_sfrm_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_sfrm_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `t3_mod_form_submissions_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t1_mod_form_submissions_records` LIKE `t3_mod_form_submissions_records`;
CREATE TABLE IF NOT EXISTS `t1_mod_form_submissions_records_co_owners`
  LIKE `t3_mod_form_submissions_records_co_owners`;

CREATE TABLE IF NOT EXISTS `t3_mod_form_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(191) NOT NULL,
  `first_name` VARCHAR(64) NOT NULL DEFAULT '',
  `last_name` VARCHAR(64) DEFAULT NULL,
  `form_key` VARCHAR(96) NOT NULL DEFAULT 'newsletter',
  `contact_payload_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`contact_payload_json` IS NULL OR json_valid(`contact_payload_json`)),
  `consents_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`consents_json` IS NULL OR json_valid(`consents_json`)),
  `purpose` VARCHAR(32) NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `campaigns_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`campaigns_json`)),
  `metadata_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`metadata_json` IS NULL OR json_valid(`metadata_json`)),
  `owner_user_id` INT UNSIGNED DEFAULT NULL,
  `expires_at` DATETIME(6) NOT NULL,
  `used_at` DATETIME(6) DEFAULT NULL,
  `revoked_at` DATETIME(6) DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t3_form_token_hash` (`token_hash`),
  KEY `idx_t3_frm_tok_email_purp` (`email`, `purpose`, `used_at`, `revoked_at`, `expires_at`),
  KEY `idx_t3_frm_tok_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_form_stats_daily` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stat_date` DATE NOT NULL,
  `form_key` VARCHAR(96) NOT NULL,
  `page_id` INT UNSIGNED DEFAULT NULL,
  `views_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `accepted_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `confirmed_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `materialized_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `rejected_spam_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `rejected_validation_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t3_form_stats_date_key` (`stat_date`, `form_key`),
  KEY `idx_t3_form_stats_key_date` (`form_key`, `stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t1_mod_form_stats_daily` LIKE `t3_mod_form_stats_daily`;
