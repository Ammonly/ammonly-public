-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Security - Schema (Part 1)
-- Description: Core tables for security logs, account lockouts, and unlock tokens
-- ============================================================================

-- Table Structure: p_logs_security_records
CREATE TABLE IF NOT EXISTS `p_logs_security_records` (
    `id`             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_type`     VARCHAR(64)     NOT NULL,
    `severity`       VARCHAR(16)     NOT NULL,
    `message`        VARCHAR(500)    NOT NULL,
    `context`        JSON            NULL DEFAULT NULL,
    `actor_id`       INT UNSIGNED    NULL DEFAULT NULL,
    `ip_address`     VARCHAR(45)     NOT NULL,
    `user_agent`     VARCHAR(512)    NULL DEFAULT NULL,
    `request_uri`    VARCHAR(255)    NULL DEFAULT NULL,
    `request_method` VARCHAR(16)     NULL DEFAULT NULL,
    `request_id`     VARCHAR(64)     NULL DEFAULT NULL,
    `created_at`     DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    KEY `idx_sec_event_type_time` (`event_type`, `created_at`),
    KEY `idx_sec_severity_time`   (`severity`, `created_at`),
    KEY `idx_sec_actor`           (`actor_id`),
    KEY `idx_sec_ip`              (`ip_address`),
    KEY `idx_sec_request_id`      (`request_id`),
    KEY `idx_sec_created_at`      (`created_at`),
    CONSTRAINT `fk_sec_actor` FOREIGN KEY (`actor_id`)
        REFERENCES `p_mod_users_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_logs_security_records` LIKE `p_logs_security_records`;
CREATE TABLE IF NOT EXISTS `c_logs_security_records` LIKE `p_logs_security_records`;
CREATE TABLE IF NOT EXISTS `s_logs_security_records` LIKE `p_logs_security_records`;

-- Table Structure: p_sys_account_lockouts
CREATE TABLE IF NOT EXISTS `p_sys_account_lockouts` (
    `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subject_type`          ENUM('admin', 'user', 'customer') NOT NULL DEFAULT 'admin',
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
    `shared_with`           LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                                CHECK (json_valid(`shared_with`)),
    `is_shared`             TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_lockout_subject`     (`subject_type`, `subject_id`, `status`),
    KEY `idx_lockout_login`       (`login_identifier`, `status`),
    KEY `idx_lockout_dates`       (`status`, `locked_until`),
    KEY `idx_lockout_lifecycle`   (`special_access`, `status`, `locked_at`),
    KEY `idx_lockout_type_locked` (`lockout_type`, `locked_at`),
    CONSTRAINT `fk_lockout_subject_admin` FOREIGN KEY (`subject_id`)
        REFERENCES `p_mod_users_records` (`id`) ON DELETE CASCADE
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
    `shared_with`           LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                                CHECK (json_valid(`shared_with`)),
    `is_shared`             TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_h_lockout_subject`     (`subject_type`, `subject_id`, `status`),
    KEY `idx_h_lockout_login`       (`login_identifier`, `status`),
    KEY `idx_h_lockout_dates`       (`status`, `locked_until`),
    KEY `idx_h_lockout_lifecycle`   (`special_access`, `status`, `locked_at`),
    KEY `idx_h_lockout_type_locked` (`lockout_type`, `locked_at`),
    CONSTRAINT `fk_h_lockout_subject_user` FOREIGN KEY (`subject_id`)
        REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: c_sys_account_lockouts
CREATE TABLE IF NOT EXISTS `c_sys_account_lockouts` (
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
    `shared_with`           LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                                CHECK (json_valid(`shared_with`)),
    `is_shared`             TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_c_lockout_subject`     (`subject_type`, `subject_id`, `status`),
    KEY `idx_c_lockout_login`       (`login_identifier`, `status`),
    KEY `idx_c_lockout_dates`       (`status`, `locked_until`),
    KEY `idx_c_lockout_lifecycle`   (`special_access`, `status`, `locked_at`),
    KEY `idx_c_lockout_type_locked` (`lockout_type`, `locked_at`),
    CONSTRAINT `fk_c_lockout_subject_user` FOREIGN KEY (`subject_id`)
        REFERENCES `c_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: s_sys_account_lockouts
CREATE TABLE IF NOT EXISTS `s_sys_account_lockouts` (
    `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subject_type`          ENUM('admin', 'user', 'customer') NOT NULL DEFAULT 'customer',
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
    `shared_with`           LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                                CHECK (json_valid(`shared_with`)),
    `is_shared`             TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_s_lockout_subject`     (`subject_type`, `subject_id`, `status`),
    KEY `idx_s_lockout_login`       (`login_identifier`, `status`),
    KEY `idx_s_lockout_dates`       (`status`, `locked_until`),
    KEY `idx_s_lockout_lifecycle`   (`special_access`, `status`, `locked_at`),
    KEY `idx_s_lockout_type_locked` (`lockout_type`, `locked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: p_sys_account_unlock_tokens
CREATE TABLE IF NOT EXISTS `p_sys_account_unlock_tokens` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subject_type` ENUM('admin', 'user', 'customer') NOT NULL DEFAULT 'admin',
    `subject_id`   INT UNSIGNED NOT NULL,
    `lockout_id`   INT UNSIGNED NOT NULL,
    `token_hash`   VARCHAR(64) NOT NULL,
    `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `expires_at`   DATETIME(6) NOT NULL,
    `consumed_at`  DATETIME(6) NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_unlock_token`   (`token_hash`, `expires_at`),
    KEY `idx_unlock_subject` (`subject_type`, `subject_id`),
    CONSTRAINT `fk_unlock_lockout` FOREIGN KEY (`lockout_id`)
        REFERENCES `p_sys_account_lockouts` (`id`) ON DELETE CASCADE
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

-- Table Structure: s_sys_account_unlock_tokens
CREATE TABLE IF NOT EXISTS `s_sys_account_unlock_tokens` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subject_type` ENUM('admin', 'user', 'customer') NOT NULL DEFAULT 'customer',
    `subject_id`   INT UNSIGNED NOT NULL,
    `lockout_id`   INT UNSIGNED NOT NULL,
    `token_hash`   VARCHAR(64) NOT NULL,
    `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `expires_at`   DATETIME(6) NOT NULL,
    `consumed_at`  DATETIME(6) NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_s_unlock_token`   (`token_hash`, `expires_at`),
    KEY `idx_s_unlock_subject` (`subject_type`, `subject_id`),
    CONSTRAINT `fk_s_unlock_lockout` FOREIGN KEY (`lockout_id`)
        REFERENCES `s_sys_account_lockouts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: c_sys_account_unlock_tokens
CREATE TABLE IF NOT EXISTS `c_sys_account_unlock_tokens` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `subject_type` ENUM('admin', 'user', 'customer') NOT NULL DEFAULT 'user',
    `subject_id`   INT UNSIGNED NOT NULL,
    `lockout_id`   INT UNSIGNED NOT NULL,
    `token_hash`   VARCHAR(64) NOT NULL,
    `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `expires_at`   DATETIME(6) NOT NULL,
    `consumed_at`  DATETIME(6) NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_c_unlock_token`   (`token_hash`, `expires_at`),
    KEY `idx_c_unlock_subject` (`subject_type`, `subject_id`),
    CONSTRAINT `fk_c_unlock_lockout` FOREIGN KEY (`lockout_id`)
        REFERENCES `c_sys_account_lockouts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
