-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_prefix_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_prefix_records` (
    `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `module_id`         INT UNSIGNED NOT NULL,
    `field_id`          INT UNSIGNED NOT NULL,
    `name`              VARCHAR(128) NOT NULL,
    `prefix`            VARCHAR(64)  NULL DEFAULT '',
    `postfix`           VARCHAR(64)  NULL DEFAULT '',
    `pattern`           VARCHAR(128) NULL DEFAULT NULL,
    `leading_zeros`     INT UNSIGNED NOT NULL DEFAULT 0,
    `start_number`      INT UNSIGNED NOT NULL DEFAULT 1,
    `current_number`    INT UNSIGNED NOT NULL DEFAULT 1,
    `step`              INT UNSIGNED NOT NULL DEFAULT 1,
    `reset_frequency`   VARCHAR(32)  NOT NULL DEFAULT 'never',
    `last_reset_date`   DATETIME     NULL DEFAULT NULL,
    `picklist_field_id` INT UNSIGNED NULL DEFAULT NULL,
    `is_active`         TINYINT(1)   NOT NULL DEFAULT 1,
    `status`            VARCHAR(32)  NOT NULL DEFAULT 'active' COMMENT 'Prefix lifecycle status',
    `description`       VARCHAR(255) NULL DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`        DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`        DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`        INT UNSIGNED NOT NULL,
    `owner`             INT UNSIGNED NOT NULL,
    `co_owners`         JSON         NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_prefix_module_field`  (`module_id`, `field_id`),
    KEY `idx_prefix_module_id`           (`module_id`),
    KEY `idx_prefix_field_id`            (`field_id`),
    KEY `idx_prefix_is_active`           (`is_active`),
    KEY `idx_prefix_status`              (`status`),
    KEY `idx_prefix_special_access` (`special_access`),
    KEY `idx_prefix_created_by`          (`created_by`),
    KEY `idx_prefix_owner`               (`owner`),
    CONSTRAINT `fk_prefix_module`        FOREIGN KEY (`module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_prefix_field`         FOREIGN KEY (`field_id`)
        REFERENCES `p_core_field_records` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_prefix_picklist_fld`  FOREIGN KEY (`picklist_field_id`)
        REFERENCES `p_core_field_records` (`id`) ON DELETE SET NULL,
    KEY `idx_p_core_prefix_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_prefix_records` LIKE `p_core_prefix_records`;
CREATE TABLE IF NOT EXISTS `c_core_prefix_records` LIKE `p_core_prefix_records`;
CREATE TABLE IF NOT EXISTS `s_core_prefix_records` LIKE `p_core_prefix_records`;

-- Isolated Sub-Series Counters (e.g. INV/COMP/00001 vs INV/PERS/00001 without sequence gaps)
CREATE TABLE IF NOT EXISTS `p_core_prefix_series_counters` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `prefix_id`       INT UNSIGNED NOT NULL,
    `series_key`      VARCHAR(128) NOT NULL,
    `period_key`      VARCHAR(32)  NOT NULL DEFAULT 'all',
    `current_number`  INT UNSIGNED NOT NULL DEFAULT 1,
    `updated_at`      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_prefix_series_period` (`prefix_id`, `series_key`, `period_key`),
    KEY `idx_prefix_series_pid` (`prefix_id`),
    CONSTRAINT `fk_prefix_series_rule` FOREIGN KEY (`prefix_id`)
        REFERENCES `p_core_prefix_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_prefix_series_counters` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `prefix_id`       INT UNSIGNED NOT NULL,
    `series_key`      VARCHAR(128) NOT NULL,
    `period_key`      VARCHAR(32)  NOT NULL DEFAULT 'all',
    `current_number`  INT UNSIGNED NOT NULL DEFAULT 1,
    `updated_at`      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_h_prefix_series_period` (`prefix_id`, `series_key`, `period_key`),
    KEY `idx_h_prefix_series_pid` (`prefix_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_core_prefix_series_counters` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `prefix_id`       INT UNSIGNED NOT NULL,
    `series_key`      VARCHAR(128) NOT NULL,
    `period_key`      VARCHAR(32)  NOT NULL DEFAULT 'all',
    `current_number`  INT UNSIGNED NOT NULL DEFAULT 1,
    `updated_at`      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_c_prefix_series_period` (`prefix_id`, `series_key`, `period_key`),
    KEY `idx_c_prefix_series_pid` (`prefix_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_core_prefix_series_counters` (
    `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `prefix_id`       INT UNSIGNED NOT NULL,
    `series_key`      VARCHAR(128) NOT NULL,
    `period_key`      VARCHAR(32)  NOT NULL DEFAULT 'all',
    `current_number`  INT UNSIGNED NOT NULL DEFAULT 1,
    `updated_at`      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_s_prefix_series_period` (`prefix_id`, `series_key`, `period_key`),
    KEY `idx_s_prefix_series_pid` (`prefix_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
