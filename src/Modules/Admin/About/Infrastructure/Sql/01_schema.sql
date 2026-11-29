-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: About - Schema (Part 1)
-- Table Structure: p_core_system_requirements
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_system_requirements` (
    `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `category`          VARCHAR(50)  NOT NULL,
    `requirement_key`   VARCHAR(100) NOT NULL,
    `label`             VARCHAR(150) NOT NULL,
    `recommended_value` VARCHAR(150) NOT NULL,
    `minimum_value`     VARCHAR(150) NOT NULL,
    `severity`          ENUM('critical', 'warning', 'recommended') NOT NULL DEFAULT 'recommended',
    `description`       TEXT         NOT NULL,
    `impact_on_failure` TEXT         NOT NULL,
    `sort_order`        INT UNSIGNED NOT NULL DEFAULT 10,
    `is_active`         TINYINT(1)   NOT NULL DEFAULT 1,
    `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_sysreq_key` (`requirement_key`),
    KEY `idx_sysreq_cat_sort` (`category`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Physical System Requirements Tables
CREATE TABLE IF NOT EXISTS `h_core_system_requirements` LIKE `p_core_system_requirements`;
CREATE TABLE IF NOT EXISTS `c_core_system_requirements` LIKE `p_core_system_requirements`;
CREATE TABLE IF NOT EXISTS `s_core_system_requirements` LIKE `p_core_system_requirements`;

-- ============================================================================
-- Table Structure: p_core_system_version
-- Single Source of Truth for installed system version and full update history.
-- ============================================================================
CREATE TABLE IF NOT EXISTS `p_core_system_version` (
    `id`                 INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `version`            VARCHAR(32)      NOT NULL,
    `from_version`       VARCHAR(32)      NULL DEFAULT NULL,
    `epoch`              BIGINT UNSIGNED  NOT NULL DEFAULT 1,
    `operation_type`     ENUM('initial_install', 'manual_zip', 'remote_url', 'cli_zip', 'rollback')
                                          NOT NULL DEFAULT 'manual_zip',
    `status`             ENUM('installed', 'rolled_back', 'failed')
                                          NOT NULL DEFAULT 'installed',
    `profile`            VARCHAR(32)      NOT NULL DEFAULT 'panel',
    `package_filename`   VARCHAR(255)     NULL DEFAULT NULL,
    `package_size_bytes` BIGINT UNSIGNED  NULL DEFAULT NULL,
    `package_checksum`   VARCHAR(64)      NULL DEFAULT NULL,
    `signing_key_id`     VARCHAR(64)      NULL DEFAULT NULL,
    `files_updated`      INT UNSIGNED     NOT NULL DEFAULT 0,
    `files_deleted`      INT UNSIGNED     NOT NULL DEFAULT 0,
    `schema_changes`     INT UNSIGNED     NOT NULL DEFAULT 0,
    `duration_ms`        INT UNSIGNED     NOT NULL DEFAULT 0,
    `backup_reference`   VARCHAR(255)     NULL DEFAULT NULL,
    `actor_id`           INT UNSIGNED     NULL DEFAULT NULL,
    `applied_by`         VARCHAR(64)      NOT NULL DEFAULT 'system:update',
    `execution_log_json` MEDIUMTEXT       NULL DEFAULT NULL,
    `installed_at`       DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `special_access`     TINYINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_sysver_active_lookup` (`status`, `special_access`, `id` DESC),
    KEY `idx_sysver_version` (`version`, `installed_at` DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_system_version` LIKE `p_core_system_version`;
CREATE TABLE IF NOT EXISTS `c_core_system_version` LIKE `p_core_system_version`;
CREATE TABLE IF NOT EXISTS `s_core_system_version` LIKE `p_core_system_version`;

-- ============================================================================
-- Table Structure: p_core_system_patches
-- Independent per-tier registry of manually applied hotfix packages (List 2).
-- Never increments or mutates the primary release version in core_system_version.
-- ============================================================================
CREATE TABLE IF NOT EXISTS `p_core_system_patches` (
    `id`                    INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `patch_id`              VARCHAR(100)     NOT NULL,
    `title`                 VARCHAR(255)     NOT NULL DEFAULT '',
    `source_type`           ENUM('manual_zip', 'remote_url', 'cli_zip', 'cli_url')
                                             NOT NULL DEFAULT 'manual_zip',
    `source_reference`      VARCHAR(500)     NULL DEFAULT NULL,
    `package_size_bytes`    BIGINT UNSIGNED  NULL DEFAULT NULL,
    `package_checksum`      VARCHAR(64)      NULL DEFAULT NULL,
    `signing_key_id`        VARCHAR(64)      NULL DEFAULT NULL,
    `applied_on_version`    VARCHAR(32)      NULL DEFAULT NULL,
    `status`                ENUM('active', 'health_warning', 'rolled_back', 'superseded', 'failed')
                                             NOT NULL DEFAULT 'active',
    `superseded_by_version` VARCHAR(32)      NULL DEFAULT NULL,
    `profile`               VARCHAR(32)      NOT NULL DEFAULT 'panel',
    `files_updated`         INT UNSIGNED     NOT NULL DEFAULT 0,
    `files_deleted`         INT UNSIGNED     NOT NULL DEFAULT 0,
    `schema_changes`        INT UNSIGNED     NOT NULL DEFAULT 0,
    `duration_ms`           INT UNSIGNED     NOT NULL DEFAULT 0,
    `touched_files_json`    MEDIUMTEXT       NULL DEFAULT NULL,
    `backup_reference`      VARCHAR(255)     NULL DEFAULT NULL,
    `actor_id`              INT UNSIGNED     NULL DEFAULT NULL,
    `applied_by`            VARCHAR(64)      NOT NULL DEFAULT 'system:hotfix',
    `execution_log_json`    MEDIUMTEXT       NULL DEFAULT NULL,
    `installed_at`          DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `special_access`        TINYINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_syspatch_active_lookup` (`status`, `special_access`, `id` DESC),
    KEY `idx_syspatch_patch_id` (`patch_id`, `installed_at` DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_system_patches` LIKE `p_core_system_patches`;
CREATE TABLE IF NOT EXISTS `c_core_system_patches` LIKE `p_core_system_patches`;
CREATE TABLE IF NOT EXISTS `s_core_system_patches` LIKE `p_core_system_patches`;
