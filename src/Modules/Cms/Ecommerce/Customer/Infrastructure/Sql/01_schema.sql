-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Customer - Entities Schema
-- Table prefix: s_
-- ============================================================================

-- Table: t3_mod_users_records (Storefront registered customer accounts)
CREATE TABLE IF NOT EXISTS `t3_mod_users_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(64) NOT NULL,
  `email` varchar(191) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `first_name` varchar(64) DEFAULT NULL,
  `last_name` varchar(64) DEFAULT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `avatar_url` varchar(255) DEFAULT NULL,
  `company_name` varchar(128) DEFAULT NULL,
  `vat_id` varchar(32) DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `account_type` enum('b2c','b2b') NOT NULL DEFAULT 'b2c',
  `is_b2b_approver` tinyint(1) NOT NULL DEFAULT 0,
  `b2b_role` enum('buyer','approver') NOT NULL DEFAULT 'buyer',
  `b2b_membership_verified` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `profile_id` int(10) unsigned DEFAULT NULL,
  `access_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `is_superuser` tinyint(1) NOT NULL DEFAULT 0,
  `is_mfa_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `auth_mode` varchar(24) NOT NULL DEFAULT 'local_and_sso',
  `locale` varchar(10) NOT NULL DEFAULT 'en',
  `preferred_template_code` varchar(80) DEFAULT NULL,
  `email_verified_at` datetime(6) DEFAULT NULL,
  `terms_accepted_at` datetime(6) DEFAULT NULL,
  `last_login_at` datetime DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  `is_ai_agent` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `ai_integration_id` INT(10) UNSIGNED DEFAULT NULL,
  `ai_visibility_scope` VARCHAR(32) NOT NULL DEFAULT 'follow_acl',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_users_email` (`email`),
  KEY `idx_shop_users_status` (`is_active`),
  KEY `idx_shop_users_type` (`account_type`),
  KEY `idx_shop_users_profile_id` (`profile_id`),
  KEY `idx_shop_users_access_id` (`access_id`),
  KEY `idx_t3_mod_users_records_shared` (`is_shared`),
  KEY `idx_t3_users_ai_agent` (`is_ai_agent`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t3_mod_user_email_verifications
-- A row marks a self-registered account whose e-mail ownership has not been confirmed yet.
CREATE TABLE IF NOT EXISTS `t3_mod_user_email_verifications` (
  `user_id` int(10) unsigned NOT NULL,
  `email` varchar(191) NOT NULL,
  `token_hash` char(64) DEFAULT NULL,
  `expires_at` datetime(6) DEFAULT NULL,
  `sent_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uniq_s_user_email_verif_token` (`token_hash`),
  CONSTRAINT `fk_t3_user_email_verif_user` FOREIGN KEY (`user_id`)
    REFERENCES `t3_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t3_mod_user_mfa_tokens
CREATE TABLE IF NOT EXISTS `t3_mod_user_mfa_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `device_name` varchar(128) NOT NULL,
  `secret_encrypted` varchar(255) NOT NULL,
  `algorithm` varchar(16) NOT NULL DEFAULT 'sha1',
  `digits` tinyint(3) unsigned NOT NULL DEFAULT 6,
  `period` int(10) unsigned NOT NULL DEFAULT 30,
  `last_used_step` bigint(20) unsigned DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `last_used_at` datetime(6) DEFAULT NULL,
  `revoked_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_t3_mfa_user_access` (`user_id`,`special_access`),
  KEY `idx_t3_mfa_user_default` (`user_id`,`is_default`,`special_access`),
  CONSTRAINT `fk_t3_mfa_token_user` FOREIGN KEY (`user_id`)
    REFERENCES `t3_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t3_mod_user_mfa_recovery_codes
CREATE TABLE IF NOT EXISTS `t3_mod_user_mfa_recovery_codes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `code_hash` varchar(64) NOT NULL,
  `used_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t3_mfa_recovery_code_hash` (`code_hash`),
  KEY `idx_t3_mfa_recovery_user_used` (`user_id`,`used_at`),
  CONSTRAINT `fk_t3_mfa_recovery_user` FOREIGN KEY (`user_id`)
    REFERENCES `t3_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t3_mod_user_impersonation_grants
CREATE TABLE IF NOT EXISTS `t3_mod_user_impersonation_grants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `target_user_id` int(10) unsigned NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t3_user_target_imp` (`user_id`,`target_user_id`),
  KEY `idx_t3_impersonation_target` (`target_user_id`),
  CONSTRAINT `fk_t3_imp_user` FOREIGN KEY (`user_id`)
    REFERENCES `t3_mod_users_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_t3_imp_target` FOREIGN KEY (`target_user_id`)
    REFERENCES `t3_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t3_mod_user_sessions (Storefront session storage and history for guests and users)
CREATE TABLE IF NOT EXISTS `t3_mod_user_sessions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `session` varchar(128) NOT NULL,
  `session_hash` char(64) DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `user_type` varchar(32) NOT NULL DEFAULT 'customer',
  `impersonator_user_id` int(10) unsigned DEFAULT NULL COMMENT 'Real session holder while impersonating',
  `auth_log_id` bigint(20) unsigned DEFAULT NULL,
  `auth_method` varchar(24) NOT NULL DEFAULT 'password',
  `is_mfa_verified` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` varchar(512) DEFAULT NULL,
  `device_type` varchar(16) NOT NULL DEFAULT 'unknown',
  `browser_family` varchar(32) NOT NULL DEFAULT 'Other',
  `os_family` varchar(32) NOT NULL DEFAULT 'Other',
  `accept_language` varchar(16) DEFAULT NULL,
  `country_code` char(2) DEFAULT NULL,
  `entry_path` varchar(255) DEFAULT NULL,
  `last_path` varchar(255) DEFAULT NULL,
  `referrer_host` varchar(128) DEFAULT NULL,
  `request_count` int(10) unsigned NOT NULL DEFAULT 1,
  `data` longtext NOT NULL,
  `last_activity` int(10) unsigned NOT NULL,
  `ended_at` datetime(6) DEFAULT NULL,
  `duration_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `end_reason` varchar(24) NOT NULL DEFAULT 'active',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t3_user_sessions_session` (`session`),
  KEY `idx_t3_user_sessions_hash` (`session_hash`),
  KEY `idx_t3_user_sessions_user_id` (`user_id`),
  KEY `idx_t3_user_sessions_impersonator` (`impersonator_user_id`),
  KEY `idx_t3_user_sessions_type_user` (`user_type`,`user_id`),
  KEY `idx_t3_user_sessions_auth_log_id` (`auth_log_id`),
  KEY `idx_t3_user_sessions_special_access` (`special_access`),
  KEY `idx_t3_user_sessions_last_activity` (`last_activity`),
  KEY `idx_t3_user_sessions_user_activity` (`user_id`,`last_activity`),
  KEY `idx_t3_user_sessions_active_created` (`special_access`,`ended_at`,`created_at` DESC),
  KEY `idx_t3_user_sessions_reason_created` (`special_access`,`end_reason`,`created_at` DESC),
  KEY `idx_t3_user_sessions_device_created` (`special_access`,`device_type`,`created_at` DESC),
  KEY `idx_t3_user_sessions_backfill_geo` (`country_code`,`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t3_core_user_preference_records
CREATE TABLE IF NOT EXISTS `t3_core_user_preference_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `device_fingerprint` varchar(64) DEFAULT NULL,
  `module_name` varchar(64) DEFAULT NULL,
  `entity_type` varchar(64) DEFAULT NULL,
  `entity_id` int(10) unsigned DEFAULT NULL,
  `preference_key` varchar(128) NOT NULL,
  `preference_value` json NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_t3_user_preference_scope` (
    `user_id`,`device_fingerprint`,`module_name`,`entity_type`,`entity_id`,`preference_key`
  ),
  KEY `idx_t3_user_pref_lookup` (`user_id`,`preference_key`),
  KEY `idx_t3_user_pref_mod_lookup` (`user_id`,`module_name`,`preference_key`),
  CONSTRAINT `fk_t3_user_pref_user_id` FOREIGN KEY (`user_id`)
    REFERENCES `t3_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t3_core_filter_user_columns
CREATE TABLE IF NOT EXISTS `t3_core_filter_user_columns` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filter_id`      INT UNSIGNED NOT NULL,
    `user_id`        INT UNSIGNED NOT NULL,
    `visible_fields` JSON         NOT NULL,
    `created_at`     DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_t3_filter_user_col` (`filter_id`, `user_id`),
    KEY `idx_t3_filter_user_col_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t3_core_record_favorites
CREATE TABLE IF NOT EXISTS `t3_core_record_favorites` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `module_name` VARCHAR(64)     NOT NULL,
    `record_id`   INT UNSIGNED    NOT NULL,
    `user_id`     INT UNSIGNED    NOT NULL,
    `created_at`  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_t3_favorites_module_record_user` (`module_name`, `record_id`, `user_id`),
    KEY `idx_t3_favorites_lookup` (`module_name`, `user_id`, `record_id`),
    KEY `idx_t3_favorites_record` (`module_name`, `record_id`),
    KEY `idx_t3_favorites_user`   (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
