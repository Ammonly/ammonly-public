-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: t1_core_filter_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_core_filter_records` (
    `id`             INT UNSIGNED        NOT NULL AUTO_INCREMENT,
    `module_id`      INT UNSIGNED        NOT NULL,
    `name`           VARCHAR(64)         NOT NULL,
    `label`          VARCHAR(128)        NOT NULL,
    `icon_class`     VARCHAR(64)         NOT NULL DEFAULT 'bi bi-filter',
    `visible_fields` JSON                NOT NULL,
    `default_sort`   VARCHAR(64)         NOT NULL DEFAULT 'id',
    `default_order`  ENUM('ASC', 'DESC') NOT NULL DEFAULT 'DESC',
    `per_page`       SMALLINT UNSIGNED   NOT NULL DEFAULT 15,
    `is_default`     TINYINT(1)          NOT NULL DEFAULT 0,
    `is_system`      TINYINT(1)          NOT NULL DEFAULT 0,
    `status`         VARCHAR(32)         NOT NULL DEFAULT 'active' COMMENT 'Filter lifecycle status',
    `scope`          ENUM('private', 'public') NOT NULL DEFAULT 'private',
    `description`    TEXT                NULL DEFAULT NULL,
    `conditions`     JSON                NULL DEFAULT NULL,
    `origin`         VARCHAR(16) NOT NULL DEFAULT 'core' COMMENT 'Catalog row origin',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)         NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)         NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED        NOT NULL,
    `owner`          INT UNSIGNED        NOT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_core_filter_module_name` (`module_id`, `name`),
    KEY `idx_filter_module_default` (`module_id`, `is_default`),
    KEY `idx_filter_module_system`  (`module_id`, `is_system`),
    KEY `idx_filter_module_sort`    (`module_id`, `is_default`, `is_system`, `label`),
    KEY `idx_filter_status`         (`status`),
    KEY `idx_filter_scope`          (`scope`),
    KEY `idx_filter_created_by`     (`created_by`),
    KEY `idx_filter_owner`          (`owner`),
    CONSTRAINT `fk_filter_module`     FOREIGN KEY (`module_id`)
        REFERENCES `t1_core_module_records` (`id`) ON DELETE CASCADE,
    KEY `idx_t1_core_filter_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `t2_core_filter_records` LIKE `t1_core_filter_records`;
CREATE TABLE IF NOT EXISTS `t3_core_filter_records` LIKE `t1_core_filter_records`;

-- ============================================================================
-- Table Structure: Per-Tier Filter User Columns
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_core_filter_user_columns` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filter_id`      INT UNSIGNED NOT NULL,
    `user_id`        INT UNSIGNED NOT NULL,
    `visible_fields` JSON         NOT NULL,
    `created_at`     DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_t1_filter_user_col` (`filter_id`, `user_id`),
    KEY `idx_t1_filter_user_col_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_core_filter_user_columns` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `filter_id`      INT UNSIGNED NOT NULL,
    `user_id`        INT UNSIGNED NOT NULL,
    `visible_fields` JSON         NOT NULL,
    `created_at`     DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)  NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_user_filter_user_col` (`filter_id`, `user_id`),
    KEY `idx_user_filter_user_col_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
