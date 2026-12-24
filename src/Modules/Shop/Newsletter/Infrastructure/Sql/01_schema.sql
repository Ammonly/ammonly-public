-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Newsletter - CRUD Event Ledger & DOI Tokens (Module 130)
-- Table prefix: s_ (per-user owner isolated via built-in Engine CBAC)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `s_mod_newsletter_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_uuid` CHAR(36) NOT NULL,
  `campaign_public_name` VARCHAR(191) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `first_name` VARCHAR(64) NOT NULL DEFAULT '',
  `last_name` VARCHAR(64) DEFAULT NULL,
  `contact_payload_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`contact_payload_json` IS NULL OR json_valid(`contact_payload_json`)),
  `newsletter_status` VARCHAR(32) NOT NULL DEFAULT 'subscribed',
  `requested_action` VARCHAR(32) NOT NULL DEFAULT 'subscribe',
  `occurred_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(512) DEFAULT NULL,
  `source` VARCHAR(64) NOT NULL DEFAULT 'shop_plugin',
  `language_code` VARCHAR(12) NOT NULL DEFAULT 'en',
  `consent_version` VARCHAR(32) DEFAULT NULL,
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
  UNIQUE KEY `uk_s_newsletter_event_uuid` (`event_uuid`),
  KEY `idx_s_nwl_email_cmp_acc_occ` (`email`, `campaign_public_name`, `special_access`, `occurred_at`, `id`),
  KEY `idx_s_nwl_owner_acc_occ` (`owner`, `special_access`, `occurred_at`, `id`),
  KEY `idx_s_nwl_status_acc_occ` (`newsletter_status`, `special_access`, `occurred_at`),
  KEY `idx_s_nwl_updated_at` (`updated_at`),
  KEY `idx_s_nwl_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_s_mod_newsletter_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_newsletter_records_co_owners` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `record_id` INT UNSIGNED NOT NULL,
  `owner_type` ENUM('user','structure') NOT NULL DEFAULT 'user',
  `user_id` INT UNSIGNED DEFAULT NULL,
  `structure_id` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_snwl_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_snwl_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_snwl_co_user` (`user_id`, `record_id`),
  KEY `idx_snwl_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_snwl_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `s_mod_newsletter_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_newsletter_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(191) NOT NULL,
  `first_name` VARCHAR(64) NOT NULL DEFAULT '',
  `last_name` VARCHAR(64) DEFAULT NULL,
  `contact_payload_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`contact_payload_json` IS NULL OR json_valid(`contact_payload_json`)),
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
  UNIQUE KEY `uk_s_newsletter_token_hash` (`token_hash`),
  KEY `idx_s_nwl_tok_email_purp` (`email`, `purpose`, `used_at`, `revoked_at`, `expires_at`),
  KEY `idx_s_nwl_tok_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
