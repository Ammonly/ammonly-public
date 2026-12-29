-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: t1_core_tag_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_core_tag_records` (
    `id`             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `module_id`      INT UNSIGNED     NOT NULL,
    `name`           VARCHAR(64)      NOT NULL,
    `label`          VARCHAR(128)     NOT NULL,
    `description`    VARCHAR(255)     NULL DEFAULT NULL,
    `is_system`      TINYINT(1)       NOT NULL DEFAULT 0,
    `status`         VARCHAR(32)      NOT NULL DEFAULT 'active' COMMENT 'Tag group lifecycle status',
    `origin`         VARCHAR(16) NOT NULL DEFAULT 'core' COMMENT 'Catalog row origin',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED     NOT NULL DEFAULT 1,
    `owner`          INT UNSIGNED     NOT NULL DEFAULT 1,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_tag_module_name` (`module_id`, `name`),
    KEY `idx_tag_module_id`         (`module_id`),
    KEY `idx_tag_status`            (`status`),
    KEY `idx_tag_created_by`        (`created_by`),
    KEY `idx_tag_owner`             (`owner`),
    CONSTRAINT `fk_tag_module` FOREIGN KEY (`module_id`)
        REFERENCES `t1_core_module_records` (`id`) ON DELETE CASCADE,
    KEY `idx_t1_core_tag_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `t2_core_tag_records` LIKE `t1_core_tag_records`;
CREATE TABLE IF NOT EXISTS `t3_core_tag_records` LIKE `t1_core_tag_records`;

-- ============================================================================
-- Table Structure: t1_core_tag_value_records (Single Unique Tag Entity per Module/Group)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_core_tag_value_records` (
    `id`             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `tag_group_id`   INT UNSIGNED     NOT NULL,
    `module_id`      INT UNSIGNED     NOT NULL,
    `value`          VARCHAR(64)      NOT NULL,
    `label`          VARCHAR(128)     NOT NULL,
    `color`          VARCHAR(32)      NULL DEFAULT 'blue',
    `sort_order`     INT              NOT NULL DEFAULT 0,
    `origin`         VARCHAR(16) NOT NULL DEFAULT 'core' COMMENT 'Catalog row origin',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/Blocked, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED     NOT NULL DEFAULT 1 COMMENT 'User ID who created this tag',
    `owner`          INT UNSIGNED     NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_tag_val_group_code` (`tag_group_id`, `value`),
    KEY `idx_tag_val_module_access`    (`module_id`, `special_access`, `sort_order`),
    KEY `idx_tag_val_group_sort`       (`tag_group_id`, `sort_order`),
    KEY `idx_tag_val_label`            (`label`),
    KEY `idx_tag_val_value`            (`value`),
    KEY `idx_tag_val_created_by`       (`created_by`),
    KEY `idx_tag_val_owner`            (`owner`),
    CONSTRAINT `fk_tag_val_parent` FOREIGN KEY (`tag_group_id`)
        REFERENCES `t1_core_tag_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `t2_core_tag_value_records` LIKE `t1_core_tag_value_records`;
CREATE TABLE IF NOT EXISTS `t3_core_tag_value_records` LIKE `t1_core_tag_value_records`;
