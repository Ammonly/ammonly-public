-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_section_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_section_records` (
    `id`                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_id`         INT UNSIGNED  NOT NULL,
    `name`              VARCHAR(64)   NOT NULL,
    `label`             VARCHAR(128)  NOT NULL,
    `icon_class`        VARCHAR(64)   NULL DEFAULT NULL,
    `sort_order`        INT           NOT NULL DEFAULT 10,
    `is_active`         TINYINT(1)    NOT NULL DEFAULT 1,
    `is_system`         TINYINT(1)    NOT NULL DEFAULT 0,
    `is_default`        TINYINT(1)    NOT NULL DEFAULT 0,
    `status`            VARCHAR(32)   NOT NULL DEFAULT 'active' COMMENT 'Section lifecycle status',
    `description`       TEXT          NULL DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`        DATETIME(6)   NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`        DATETIME(6)   NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`        INT UNSIGNED  NOT NULL,
    `owner`             INT UNSIGNED  NOT NULL,
    `co_owners`         JSON          NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_section_module_name` (`module_id`, `name`),
    KEY `idx_section_module_sort`       (`module_id`, `sort_order`),
    KEY `idx_section_status`            (`status`),
    KEY `idx_section_special_access` (`special_access`),
    KEY `idx_section_created_by`        (`created_by`),
    KEY `idx_section_owner`             (`owner`),
    CONSTRAINT `fk_section_module`     FOREIGN KEY (`module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    KEY `idx_p_core_section_records_shared` (`is_shared`)
) ENGINE=InnoDB AUTO_INCREMENT=1000 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_section_records` LIKE `p_core_section_records`;
CREATE TABLE IF NOT EXISTS `c_core_section_records` LIKE `p_core_section_records`;
CREATE TABLE IF NOT EXISTS `s_core_section_records` LIKE `p_core_section_records`;
