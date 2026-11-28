-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_settings_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_settings_records` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `category`      VARCHAR(64)  NOT NULL DEFAULT 'general',
    `setting_key`   VARCHAR(64)  NOT NULL,
    `name`          VARCHAR(128) NOT NULL DEFAULT '',
    `status`        VARCHAR(32)  NOT NULL DEFAULT 'active',
    `setting_value` TEXT         NULL DEFAULT NULL,
    `value_type`    VARCHAR(32)  NOT NULL DEFAULT 'string'
        COMMENT 'Expected type: string, integer, boolean, json, encrypted',
    `description`   VARCHAR(255) NULL DEFAULT NULL,
    `used_by`       VARCHAR(255) NULL DEFAULT NULL,
    `is_system`     TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT 'System-critical setting — cannot be deleted via UI',
    `is_readonly`   TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT 'Key is locked — value can be read but not changed via UI',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`    DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`    DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`    INT UNSIGNED NOT NULL,
    `owner`         INT UNSIGNED NOT NULL,
    `co_owners`     JSON         NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_settings_key`          (`setting_key`),
    KEY            `idx_settings_name`          (`name`),
    KEY            `idx_settings_status`        (`status`),
    KEY            `idx_settings_category`      (`category`),
    KEY            `idx_settings_value_type`    (`value_type`),
    KEY            `idx_settings_is_system`     (`is_system`),
    KEY `idx_settings_special_access` (`special_access`),
    KEY            `idx_settings_created_by`    (`created_by`),
    KEY            `idx_settings_owner`         (`owner`),
    KEY `idx_p_core_settings_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Settings Tables (Each tier maintains its own isolated parameter catalog):
CREATE TABLE IF NOT EXISTS `h_core_settings_records` LIKE `p_core_settings_records`;
CREATE TABLE IF NOT EXISTS `c_core_settings_records` LIKE `p_core_settings_records`;
CREATE TABLE IF NOT EXISTS `s_core_settings_records` LIKE `p_core_settings_records`;

-- ============================================================================
-- Table Structure: p_core_layout_records & p_core_layout_assignments
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_layout_records` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `theme_name` VARCHAR(64) NOT NULL,
    `position_code` VARCHAR(64) NOT NULL,
    `display_name` VARCHAR(128) NOT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by` INT UNSIGNED NOT NULL,
    `owner` INT UNSIGNED NOT NULL,
    `co_owners` JSON NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_theme_position` (`theme_name`, `position_code`),
    KEY `idx_layout_created_by` (`created_by`),
    KEY `idx_layout_owner` (`owner`),
    KEY `idx_layout_theme_name` (`theme_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_layout_records` LIKE `p_core_layout_records`;
CREATE TABLE IF NOT EXISTS `c_core_layout_records` LIKE `p_core_layout_records`;
CREATE TABLE IF NOT EXISTS `s_core_layout_records` LIKE `p_core_layout_records`;

CREATE TABLE IF NOT EXISTS `p_core_layout_assignments` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `position_id` INT UNSIGNED NOT NULL,
    `block_class` VARCHAR(128) NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by` INT UNSIGNED NOT NULL,
    `owner` INT UNSIGNED NOT NULL,
    `co_owners` JSON NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_block_pos` (`position_id`, `block_class`),
    KEY `idx_block_pos` (`position_id`),
    KEY `idx_assignments_pos_active_sort` (`position_id`, `is_active`, `sort_order`),
    KEY `idx_assignments_created_by` (`created_by`),
    KEY `idx_assignments_owner` (`owner`),
    KEY `idx_assignments_is_active` (`is_active`),
    CONSTRAINT `fk_block_pos` FOREIGN KEY (`position_id`)
        REFERENCES `p_core_layout_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_layout_assignments` LIKE `p_core_layout_assignments`;
CREATE TABLE IF NOT EXISTS `c_core_layout_assignments` LIKE `p_core_layout_assignments`;
CREATE TABLE IF NOT EXISTS `s_core_layout_assignments` LIKE `p_core_layout_assignments`;
