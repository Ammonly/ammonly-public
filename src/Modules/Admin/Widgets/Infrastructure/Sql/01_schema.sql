-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_widget_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_widget_records` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(64)  NOT NULL,
    `label`          VARCHAR(128) NOT NULL,
    `category`       VARCHAR(64)  NOT NULL DEFAULT 'general',
    `handler_class`  VARCHAR(255) NULL DEFAULT NULL,
    `default_w`      TINYINT UNSIGNED NOT NULL DEFAULT 12,
    `default_h`      TINYINT UNSIGNED NOT NULL DEFAULT 6,
    `min_w`          TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `max_w`          TINYINT UNSIGNED NOT NULL DEFAULT 12,
    `min_h`          TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `max_h`          TINYINT UNSIGNED NOT NULL DEFAULT 24,
    `is_resizable`   TINYINT(1)   NOT NULL DEFAULT 1,
    `is_movable`     TINYINT(1)   NOT NULL DEFAULT 1,
    `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
    `is_system`      TINYINT(1)   NOT NULL DEFAULT 0,
    `status`         VARCHAR(32)  NOT NULL DEFAULT 'active' COMMENT 'Widget lifecycle status',
    `target_tier`    ENUM('panel', 'helpdesk', 'crm', 'shop', 'all')
        NOT NULL DEFAULT 'crm'
        COMMENT 'Target deployment tier: panel, helpdesk, crm, shop, or all',
    `description`    VARCHAR(255) NULL DEFAULT NULL,
    `default_params` JSON         NULL DEFAULT NULL,
    `allowed_modules` JSON        NULL DEFAULT NULL
        COMMENT 'Optional JSON array of module names where this widget is featured',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED NOT NULL,
    `owner`          INT UNSIGNED NOT NULL,
    `co_owners`      JSON         NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_widget_name`          (`name`),
    KEY        `idx_widget_category`     (`category`),
    KEY        `idx_widget_target_tier`  (`target_tier`),
    KEY        `idx_widget_is_active`    (`is_active`),
    KEY        `idx_widget_status`       (`status`),
    KEY `idx_widget_special_access` (`special_access`),
    KEY        `idx_widget_created_by`   (`created_by`),
    KEY        `idx_widget_owner`        (`owner`),
    KEY `idx_p_core_widget_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_widget_records` LIKE `p_core_widget_records`;
CREATE TABLE IF NOT EXISTS `c_core_widget_records` LIKE `p_core_widget_records`;
CREATE TABLE IF NOT EXISTS `s_core_widget_records` LIKE `p_core_widget_records`;
