-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Helpdesk Users - Schema (Part 1)
-- Canonical table definition for Helpdesk user identities and sessions.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_users_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(64) NOT NULL,
  `first_name` varchar(100) DEFAULT NULL COMMENT 'First name',
  `last_name` varchar(100) DEFAULT NULL COMMENT 'Last name',
  `email` varchar(128) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `phone` varchar(32) DEFAULT NULL COMMENT 'Phone number',
  `avatar_url` varchar(255) DEFAULT NULL COMMENT 'Avatar URL',
  `company_id` int(10) unsigned DEFAULT NULL COMMENT 'Helpdesk Company ID',
  `contact_id` int(10) unsigned DEFAULT NULL COMMENT 'CRM Contact ID for sync tracking',
  `locale` varchar(12) NOT NULL DEFAULT 'pl',
  `preferred_template_code` varchar(80) DEFAULT NULL COMMENT 'Preferred shell template code for this user',
  `timezone` varchar(64) NOT NULL DEFAULT 'Europe/Warsaw',
  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Account status: active, inactive, locked',
  `role` varchar(32) NOT NULL DEFAULT 'customer' COMMENT 'Helpdesk role: customer, agent, supervisor',
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'Superior helpdesk user ID',
  `profile_id` int(10) unsigned DEFAULT NULL COMMENT 'Assigned functional profile ID',
  `access_id` int(10) unsigned DEFAULT NULL COMMENT 'Assigned data access scope ID',
  `structure_id` int(10) unsigned DEFAULT NULL COMMENT 'Assigned organization unit ID',
  `is_superuser` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Superuser status flag',
  `is_mfa_enabled` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Multi-factor authentication active flag',
  `auth_mode` varchar(24) NOT NULL DEFAULT 'local_and_sso' COMMENT 'Auth mode: local_and_sso, local_only, sso_only',
  `hide_pinned_menu` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Hide pinned menu in sidebar',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  `is_ai_agent` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `ai_integration_id` INT(10) UNSIGNED DEFAULT NULL,
  `ai_visibility_scope` VARCHAR(32) NOT NULL DEFAULT 'follow_acl',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_mod_username` (`username`),
  UNIQUE KEY `uk_h_mod_email` (`email`),
  KEY `idx_h_mod_status` (`status`),
  KEY `idx_h_mod_role` (`role`),
  KEY `idx_h_mod_parent_id` (`parent_id`),
  KEY `idx_h_mod_profile_id` (`profile_id`),
  KEY `idx_h_mod_access_id` (`access_id`),
  KEY `idx_h_mod_structure_id` (`structure_id`),
  KEY `idx_h_mod_company_id` (`company_id`),
  KEY `idx_h_mod_contact_id` (`contact_id`),
  KEY `idx_h_mod_created_at` (`created_at`),
  KEY `idx_h_mod_users_records_shared` (`is_shared`),
  KEY `idx_h_users_ai_agent` (`is_ai_agent`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_mod_user_sessions (Helpdesk Web Sessions & History)
CREATE TABLE IF NOT EXISTS `h_mod_user_sessions` (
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
  `last_activity` int(10) unsigned NOT NULL DEFAULT 0,
  `expires_at` int(10) unsigned DEFAULT NULL,
  `ended_at` datetime(6) DEFAULT NULL,
  `duration_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `end_reason` varchar(24) NOT NULL DEFAULT 'active',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_user_sessions_session` (`session`),
  KEY `idx_h_user_sessions_hash` (`session_hash`),
  KEY `idx_h_user_sessions_user_id` (`user_id`),
  KEY `idx_h_user_sessions_impersonator` (`impersonator_user_id`),
  KEY `idx_h_user_sessions_type_user` (`user_type`,`user_id`),
  KEY `idx_h_user_sessions_auth_log_id` (`auth_log_id`),
  KEY `idx_h_user_sessions_special_access` (`special_access`),
  KEY `idx_h_user_sessions_last_activity` (`last_activity`),
  KEY `idx_h_user_sessions_user_activity` (`user_id`,`last_activity`),
  KEY `idx_h_user_sessions_active_created` (`special_access`,`ended_at`,`created_at` DESC),
  KEY `idx_h_user_sessions_reason_created` (`special_access`,`end_reason`,`created_at` DESC),
  KEY `idx_h_user_sessions_device_created` (`special_access`,`device_type`,`created_at` DESC),
  KEY `idx_h_user_sessions_backfill_geo` (`country_code`,`ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_mod_user_mfa_tokens
CREATE TABLE IF NOT EXISTS `h_mod_user_mfa_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `device_name` varchar(128) NOT NULL,
  `secret_encrypted` varchar(255) NOT NULL,
  `algorithm` varchar(16) NOT NULL DEFAULT 'sha1',
  `digits` tinyint(3) unsigned NOT NULL DEFAULT 6,
  `period` int(10) unsigned NOT NULL DEFAULT 30,
  `last_used_step` bigint(20) unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `last_used_at` datetime(6) DEFAULT NULL,
  `revoked_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_h_mfa_user_active` (`user_id`,`is_active`),
  CONSTRAINT `fk_h_mfa_token_user` FOREIGN KEY (`user_id`)
    REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_mod_user_mfa_recovery_codes
CREATE TABLE IF NOT EXISTS `h_mod_user_mfa_recovery_codes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `code_hash` varchar(64) NOT NULL,
  `used_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_mfa_rec_code_hash` (`code_hash`),
  KEY `idx_h_mfa_rec_user_used` (`user_id`,`used_at`),
  CONSTRAINT `fk_h_mfa_rec_user` FOREIGN KEY (`user_id`)
    REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_mod_user_impersonation_grants
CREATE TABLE IF NOT EXISTS `h_mod_user_impersonation_grants` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `target_user_id` int(10) unsigned NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_user_target_imp` (`user_id`,`target_user_id`),
  CONSTRAINT `fk_h_imp_user` FOREIGN KEY (`user_id`)
    REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_h_imp_target` FOREIGN KEY (`target_user_id`)
    REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_sys_account_lockouts
CREATE TABLE IF NOT EXISTS `h_sys_account_lockouts` (
    `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subject_type`          ENUM('admin', 'user', 'customer') NOT NULL DEFAULT 'user',
    `subject_id`            INT UNSIGNED NULL DEFAULT NULL,
    `login_identifier`      VARCHAR(128) NOT NULL,
    `lockout_type`          ENUM('brute_force', 'ip_abuse', 'manual_admin') NOT NULL DEFAULT 'brute_force',
    `status`                ENUM('active', 'expired', 'unlocked_by_admin', 'unlocked_by_user') NOT NULL
                                DEFAULT 'active',
    `failed_attempts_count` INT UNSIGNED NOT NULL DEFAULT 10,
    `source_ips`            JSON NOT NULL,
    `last_user_agent`       VARCHAR(512) NULL DEFAULT NULL,
    `locked_at`             DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `locked_until`          DATETIME(6) NULL DEFAULT NULL,
    `unlocked_at`           DATETIME(6) NULL DEFAULT NULL,
    `unlocked_by_user_id`   INT UNSIGNED NULL DEFAULT NULL,
    `unlock_note`           VARCHAR(255) NULL DEFAULT NULL,
    `special_access`        TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at`            DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`            DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`            INT UNSIGNED NOT NULL DEFAULT 1,
    `owner`                 INT UNSIGNED NOT NULL DEFAULT 1,
    `owner_type`            ENUM('user', 'structure') NOT NULL DEFAULT 'user',
    `co_owners`             LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                                CHECK (json_valid(`co_owners`)),
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_h_lockout_subject`     (`subject_type`, `subject_id`, `status`),
    KEY `idx_h_lockout_login`       (`login_identifier`, `status`),
    KEY `idx_h_lockout_dates`       (`status`, `locked_until`),
    KEY `idx_h_lockout_lifecycle`   (`special_access`, `status`, `locked_at`),
    KEY `idx_h_lockout_type_locked` (`lockout_type`, `locked_at`),
    CONSTRAINT `fk_h_lockout_subject_user` FOREIGN KEY (`subject_id`)
        REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE,
    KEY `idx_h_sys_account_lockouts_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_sys_account_unlock_tokens
CREATE TABLE IF NOT EXISTS `h_sys_account_unlock_tokens` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subject_type` ENUM('admin', 'user', 'customer') NOT NULL DEFAULT 'user',
    `subject_id`   INT UNSIGNED NOT NULL,
    `lockout_id`   INT UNSIGNED NOT NULL,
    `token_hash`   VARCHAR(64) NOT NULL,
    `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `expires_at`   DATETIME(6) NOT NULL,
    `consumed_at`  DATETIME(6) NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_h_unlock_token`   (`token_hash`, `expires_at`),
    KEY `idx_h_unlock_subject` (`subject_type`, `subject_id`),
    CONSTRAINT `fk_h_unlock_lockout` FOREIGN KEY (`lockout_id`)
        REFERENCES `h_sys_account_lockouts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_core_user_preference_records
CREATE TABLE IF NOT EXISTS `h_core_user_preference_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `device_fingerprint` varchar(64) DEFAULT NULL COMMENT 'Device identifier',
  `module_name` varchar(64) DEFAULT NULL COMMENT 'Module name',
  `entity_type` varchar(64) DEFAULT NULL COMMENT 'Entity type',
  `entity_id` int(10) unsigned DEFAULT NULL COMMENT 'Entity identifier',
  `preference_key` varchar(128) NOT NULL COMMENT 'Preference key name',
  `preference_value` json NOT NULL COMMENT 'JSON-encoded preference value',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_user_preference_scope` (
    `user_id`,`device_fingerprint`,`module_name`,`entity_type`,`entity_id`,`preference_key`
  ),
  KEY `idx_h_user_pref_lookup` (`user_id`,`preference_key`),
  KEY `idx_h_user_pref_mod_lookup` (`user_id`,`module_name`,`preference_key`),
  CONSTRAINT `fk_h_user_pref_user_id` FOREIGN KEY (`user_id`)
    REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_core_filter_user_columns
CREATE TABLE IF NOT EXISTS `h_core_filter_user_columns` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filter_id`      INT UNSIGNED NOT NULL,
    `user_id`        INT UNSIGNED NOT NULL,
    `visible_fields` JSON         NOT NULL,
    `created_at`     DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_h_filter_user_col` (`filter_id`, `user_id`),
    KEY `idx_h_filter_user_col_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: h_core_record_favorites
CREATE TABLE IF NOT EXISTS `h_core_record_favorites` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `module_name` VARCHAR(64)     NOT NULL,
    `record_id`   INT UNSIGNED    NOT NULL,
    `user_id`     INT UNSIGNED    NOT NULL,
    `created_at`  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_h_favorites_module_record_user` (`module_name`, `record_id`, `user_id`),
    KEY `idx_h_favorites_lookup` (`module_name`, `user_id`, `record_id`),
    KEY `idx_h_favorites_record` (`module_name`, `record_id`),
    KEY `idx_h_favorites_user`   (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
