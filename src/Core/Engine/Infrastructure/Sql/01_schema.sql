-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_record_co_owners
-- Description: Universal relational join table for record co-ownership and ACL
--              (supports both user and organization structure assignments).
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_record_co_owners` (
    `id`           BIGINT UNSIGNED            NOT NULL AUTO_INCREMENT,
    `module_name`  VARCHAR(64)                NOT NULL,
    `record_id`    INT UNSIGNED               NOT NULL,
    `owner_type`   ENUM('user', 'structure')  NOT NULL DEFAULT 'user',
    `user_id`      INT UNSIGNED               NULL DEFAULT NULL,
    `structure_id` INT UNSIGNED               NULL DEFAULT NULL,
    `created_at`   DATETIME(6)                NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_co_owners_module_record_user` (`module_name`, `record_id`, `user_id`),
    UNIQUE KEY `uk_co_owners_module_record_structure` (`module_name`, `record_id`, `structure_id`),
    KEY `idx_co_owners_lookup`    (`module_name`, `owner_type`, `user_id`, `structure_id`, `record_id`),
    KEY `idx_co_owners_record`    (`module_name`, `record_id`),
    KEY `idx_co_owners_user`      (`user_id`),
    KEY `idx_co_owners_structure` (`structure_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Physical Co-Owners Tables
CREATE TABLE IF NOT EXISTS `h_core_record_co_owners` LIKE `p_core_record_co_owners`;
CREATE TABLE IF NOT EXISTS `c_core_record_co_owners` LIKE `p_core_record_co_owners`;
CREATE TABLE IF NOT EXISTS `s_core_record_co_owners` LIKE `p_core_record_co_owners`;

-- ============================================================================
-- Table Structure: Per-Tier Record Favorites
-- Description: Universal relational join tables for per-user favorite records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_record_favorites` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `module_name` VARCHAR(64)     NOT NULL,
    `record_id`   INT UNSIGNED    NOT NULL,
    `user_id`     INT UNSIGNED    NOT NULL,
    `created_at`  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_p_favorites_module_record_user` (`module_name`, `record_id`, `user_id`),
    KEY `idx_p_favorites_lookup` (`module_name`, `user_id`, `record_id`),
    KEY `idx_p_favorites_record` (`module_name`, `record_id`),
    KEY `idx_p_favorites_user`   (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `c_core_record_favorites` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `module_name` VARCHAR(64)     NOT NULL,
    `record_id`   INT UNSIGNED    NOT NULL,
    `user_id`     INT UNSIGNED    NOT NULL,
    `created_at`  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_c_favorites_module_record_user` (`module_name`, `record_id`, `user_id`),
    KEY `idx_c_favorites_lookup` (`module_name`, `user_id`, `record_id`),
    KEY `idx_c_favorites_record` (`module_name`, `record_id`),
    KEY `idx_c_favorites_user`   (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_core_record_favorites` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `module_name` VARCHAR(64)     NOT NULL,
    `record_id`   INT UNSIGNED    NOT NULL,
    `user_id`     INT UNSIGNED    NOT NULL,
    `created_at`  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_s_favorites_module_record_user` (`module_name`, `record_id`, `user_id`),
    KEY `idx_s_favorites_lookup` (`module_name`, `user_id`, `record_id`),
    KEY `idx_s_favorites_record` (`module_name`, `record_id`),
    KEY `idx_s_favorites_user`   (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Table Structure: p_core_record_shared_emails
-- Description: Indexed external email access table backing UIType 7009 (shared_with)
--              for cross-tier record sharing and private-record CBAC resolution.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_record_shared_emails` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `module_name` VARCHAR(64)     NOT NULL,
    `record_id`   INT UNSIGNED    NOT NULL,
    `email`       VARCHAR(190)    NOT NULL,
    `first_name`  VARCHAR(128)    NOT NULL DEFAULT '',
    `last_name`   VARCHAR(128)    NOT NULL DEFAULT '',
    `created_at`  DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_shared_emails_mod_rec_email` (`module_name`, `record_id`, `email`),
    KEY `idx_shared_email_lookup` (`email`, `module_name`, `record_id`),
    KEY `idx_shared_emails_record` (`module_name`, `record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_record_shared_emails` LIKE `p_core_record_shared_emails`;
CREATE TABLE IF NOT EXISTS `c_core_record_shared_emails` LIKE `p_core_record_shared_emails`;
CREATE TABLE IF NOT EXISTS `s_core_record_shared_emails` LIKE `p_core_record_shared_emails`;

-- ============================================================================
-- Table Structure: p_core_sharing_field_policies
-- Description: Per-tier, per-module governance toggles for owner, co_owners,
--              and shared_with managed via /system/sharing (#245).
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_sharing_field_policies` (
    `id`                INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `tier_id`           TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `module_id`         INT UNSIGNED     NOT NULL DEFAULT 0,
    `module_name`       VARCHAR(64)      NOT NULL,
    `enable_owner`      TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    `enable_co_owners`  TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    `enable_shared_with` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    `updated_by`        INT UNSIGNED     NULL DEFAULT NULL,
    `updated_at`        DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_sharing_policy_tier_mod` (`tier_id`, `module_name`),
    KEY `idx_sharing_policy_mod` (`module_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_sharing_field_policies` LIKE `p_core_sharing_field_policies`;
CREATE TABLE IF NOT EXISTS `c_core_sharing_field_policies` LIKE `p_core_sharing_field_policies`;
CREATE TABLE IF NOT EXISTS `s_core_sharing_field_policies` LIKE `p_core_sharing_field_policies`;

-- ============================================================================
-- Table Structure: p_core_record_reads
-- Description: Tier-scoped fallback table for per-user record timeline read
--              watermarks when dedicated `{records_table}_reads` is absent.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_record_reads` (
    `module_name`  VARCHAR(64)  NOT NULL,
    `record_id`    INT UNSIGNED NOT NULL,
    `user_id`      INT UNSIGNED NOT NULL,
    `last_read_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`module_name`, `record_id`, `user_id`),
    KEY `idx_record_reads_user` (`module_name`, `user_id`, `record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_record_reads` LIKE `p_core_record_reads`;
CREATE TABLE IF NOT EXISTS `c_core_record_reads` LIKE `p_core_record_reads`;
CREATE TABLE IF NOT EXISTS `s_core_record_reads` LIKE `p_core_record_reads`;
