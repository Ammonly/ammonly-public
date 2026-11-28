-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_record_widget_records
-- Catalog of widgets designed for single-record detail/edit views.
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_record_widget_records` (
    `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`              VARCHAR(64)  NOT NULL,
    `label`             VARCHAR(128) NOT NULL,
    `category`          VARCHAR(64)  NOT NULL DEFAULT 'overview',
    `widget_type`       VARCHAR(32)  NOT NULL DEFAULT 'custom',
    `handler_class`     VARCHAR(255) NULL DEFAULT NULL,
    `is_global`         TINYINT(1)   NOT NULL DEFAULT 1,
    `supported_modules` JSON         NULL DEFAULT NULL,
    `default_w`         TINYINT UNSIGNED NOT NULL DEFAULT 6,
    `default_h`         TINYINT UNSIGNED NOT NULL DEFAULT 6,
    `min_w`             TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `max_w`             TINYINT UNSIGNED NOT NULL DEFAULT 12,
    `min_h`             TINYINT UNSIGNED NOT NULL DEFAULT 2,
    `max_h`             TINYINT UNSIGNED NOT NULL DEFAULT 24,
    `is_resizable`      TINYINT(1)   NOT NULL DEFAULT 1,
    `is_movable`        TINYINT(1)   NOT NULL DEFAULT 1,
    `is_active`         TINYINT(1)   NOT NULL DEFAULT 1,
    `is_system`         TINYINT(1)   NOT NULL DEFAULT 0,
    `status`            VARCHAR(32)  NOT NULL DEFAULT 'active' COMMENT 'Widget lifecycle status',
    `description`       VARCHAR(255) NULL DEFAULT NULL,
    `default_params`    JSON         NULL DEFAULT NULL,
    `special_access`    TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`        DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`        DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`        INT UNSIGNED NOT NULL,
    `owner`             INT UNSIGNED NOT NULL,
    `co_owners`         JSON         NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_record_widget_name`        (`name`),
    KEY        `idx_record_widget_category`   (`category`),
    KEY        `idx_record_widget_type`       (`widget_type`),
    KEY        `idx_record_widget_is_global`  (`is_global`),
    KEY        `idx_record_widget_is_active`  (`is_active`),
    KEY        `idx_record_widget_status`     (`status`),
    KEY        `idx_record_widget_access`     (`special_access`),
    KEY        `idx_record_widget_created_by` (`created_by`),
    KEY        `idx_record_widget_owner`      (`owner`),
    KEY `idx_p_core_record_widget_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_record_widget_records` LIKE `p_core_record_widget_records`;
CREATE TABLE IF NOT EXISTS `c_core_record_widget_records` LIKE `p_core_record_widget_records`;
CREATE TABLE IF NOT EXISTS `s_core_record_widget_records` LIKE `p_core_record_widget_records`;

-- ============================================================================
-- Table Structure: p_core_relation_record_widget_records
-- Relations placing record widgets onto module record views (Gridstack layout).
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_relation_record_widget_records` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(64)  NOT NULL,
    `label`          VARCHAR(128) NOT NULL,
    `module_id`      INT UNSIGNED NOT NULL,
    `widget_id`      INT UNSIGNED NOT NULL,
    `view_slug`      VARCHAR(64)  NULL DEFAULT NULL COMMENT 'NULL for default view or slug from record_view_records',
    `pos_x`          TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `pos_y`          TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `width`          TINYINT UNSIGNED NOT NULL DEFAULT 6,
    `height`         TINYINT UNSIGNED NOT NULL DEFAULT 6,
    `is_locked`      TINYINT(1)   NOT NULL DEFAULT 0,
    `widget_params`  JSON         NULL DEFAULT NULL,
    `user_id`        INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL for module default layout',
    `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
    `sort_order`     INT UNSIGNED NOT NULL DEFAULT 10,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED NOT NULL,
    `owner`          INT UNSIGNED NOT NULL,
    `co_owners`      JSON         NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_rel_record_wdg_name`       (`name`),
    KEY        `idx_rel_record_wdg_module`    (`module_id`),
    KEY        `idx_rel_record_wdg_mod_view`  (`module_id`, `view_slug`, `is_active`, `sort_order`),
    KEY        `idx_rel_record_wdg_widget`    (`widget_id`),
    KEY        `idx_rel_record_wdg_user`      (`user_id`),
    KEY        `idx_rel_record_wdg_active`    (`is_active`),
    KEY        `idx_rel_record_wdg_sort`      (`sort_order`),
    KEY        `idx_rel_record_wdg_access`    (`special_access`),
    KEY        `idx_rel_record_wdg_created`   (`created_by`),
    KEY        `idx_rel_record_wdg_owner`     (`owner`),
    CONSTRAINT `fk_rel_rec_wdg_module` FOREIGN KEY (`module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rel_rec_wdg_widget` FOREIGN KEY (`widget_id`)
        REFERENCES `p_core_record_widget_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_relation_record_widget_records` LIKE `p_core_relation_record_widget_records`;
CREATE TABLE IF NOT EXISTS `c_core_relation_record_widget_records` LIKE `p_core_relation_record_widget_records`;
CREATE TABLE IF NOT EXISTS `s_core_relation_record_widget_records` LIKE `p_core_relation_record_widget_records`;
