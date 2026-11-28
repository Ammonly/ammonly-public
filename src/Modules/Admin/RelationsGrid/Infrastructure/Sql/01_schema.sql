-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_grid_tab_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_grid_tab_records` (
    `id`             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `module_id`      INT UNSIGNED     NOT NULL,
    `name`           VARCHAR(64)      NOT NULL,
    `label`          VARCHAR(128)     NOT NULL,
    `icon_class`     VARCHAR(64)      NOT NULL DEFAULT 'bi bi-grid-1x2',
    `is_default`     TINYINT(1)       NOT NULL DEFAULT 0,
    `sort_order`     INT UNSIGNED     NOT NULL DEFAULT 10,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED     NOT NULL DEFAULT 1,
    `owner`          INT UNSIGNED     NOT NULL DEFAULT 1,
    `co_owners`      JSON             NULL DEFAULT NULL,
    `shared_with`    JSON             NULL DEFAULT NULL,
    `is_shared`      TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_grid_tab_mod_owner_name` (`module_id`, `owner`, `name`),
    KEY `idx_grid_tab_mod_access_sort` (`module_id`, `special_access`, `sort_order`),
    KEY `idx_grid_tab_owner` (`owner`),
    KEY `idx_p_core_grid_tab_records_shared` (`is_shared`),
    CONSTRAINT `fk_grid_tab_module` FOREIGN KEY (`module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_grid_tab_records` LIKE `p_core_grid_tab_records`;
CREATE TABLE IF NOT EXISTS `c_core_grid_tab_records` LIKE `p_core_grid_tab_records`;
CREATE TABLE IF NOT EXISTS `s_core_grid_tab_records` LIKE `p_core_grid_tab_records`;

-- ============================================================================
-- Table Structure: p_core_relation_grid_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_relation_grid_records` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`           VARCHAR(64)  NOT NULL,
    `label`          VARCHAR(128) NOT NULL,
    `module_id`      INT UNSIGNED NOT NULL,
    `tab_id`         INT UNSIGNED NULL DEFAULT NULL,
    `widget_id`      INT UNSIGNED NOT NULL,
    `pos_x`          TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `pos_y`          TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `width`          TINYINT UNSIGNED NOT NULL DEFAULT 12,
    `height`         TINYINT UNSIGNED NOT NULL DEFAULT 6,
    `is_locked`      TINYINT(1)   NOT NULL DEFAULT 0,
    `widget_params`  JSON         NULL DEFAULT NULL,
    `is_active`      TINYINT(1)   NOT NULL DEFAULT 1,
    `status`         VARCHAR(32)  NOT NULL DEFAULT 'active' COMMENT 'Relation grid lifecycle status',
    `description`    TEXT         NULL DEFAULT NULL,
    `sort_order`     INT UNSIGNED NOT NULL DEFAULT 10,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED NOT NULL,
    `owner`          INT UNSIGNED NOT NULL,
    `co_owners`      JSON         NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_relation_grid_name`          (`name`),
    KEY        `idx_relation_grid_module`       (`module_id`),
    KEY        `idx_relation_grid_tab`          (`module_id`, `tab_id`, `is_active`),
    KEY        `idx_relation_grid_widget`       (`widget_id`),
    KEY        `idx_relation_grid_is_active`    (`is_active`),
    KEY        `idx_relation_grid_status`       (`status`),
    KEY        `idx_relation_grid_sort_order`   (`sort_order`),
    KEY        `idx_relation_grid_special_access` (`special_access`),
    KEY        `idx_relation_grid_created_by`   (`created_by`),
    KEY        `idx_relation_grid_owner`        (`owner`),
    CONSTRAINT `fk_rel_grid_module` FOREIGN KEY (`module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_rel_grid_widget` FOREIGN KEY (`widget_id`)
        REFERENCES `p_core_widget_records` (`id`) ON DELETE CASCADE,
    KEY `idx_p_core_relation_grid_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_relation_grid_records` LIKE `p_core_relation_grid_records`;
CREATE TABLE IF NOT EXISTS `c_core_relation_grid_records` LIKE `p_core_relation_grid_records`;
CREATE TABLE IF NOT EXISTS `s_core_relation_grid_records` LIKE `p_core_relation_grid_records`;

-- ============================================================================
-- Table Structure: p_core_relations_records
-- Description: Central polymorphic relation table (ID, module_id, record_id)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_relations_records` (
  `source_module_id` int(10) unsigned NOT NULL,
  `source_record_id` int(10) unsigned NOT NULL,
  `relation_key` varchar(32) NOT NULL,
  `target_module_id` int(10) unsigned NOT NULL,
  `target_record_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`source_module_id`,`source_record_id`,`relation_key`),
  KEY `idx_rel_target` (`target_module_id`,`target_record_id`),
  KEY `idx_rel_source` (`source_module_id`,`source_record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_relations_records` LIKE `p_core_relations_records`;
CREATE TABLE IF NOT EXISTS `c_core_relations_records` LIKE `p_core_relations_records`;
CREATE TABLE IF NOT EXISTS `s_core_relations_records` LIKE `p_core_relations_records`;
