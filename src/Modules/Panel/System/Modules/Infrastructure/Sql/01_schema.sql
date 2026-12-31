-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: t1_core_module_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_core_module_records` (
    `id`                       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `type`                     ENUM('crud', 'dynamic', 'log') NOT NULL DEFAULT 'crud',
    `name`                     VARCHAR(64)  NOT NULL,
    `label`                    VARCHAR(128) NOT NULL,
    `route_url`                VARCHAR(128) NOT NULL,
    `api_endpoint`             VARCHAR(128) NULL DEFAULT NULL,
    `icon_class`               VARCHAR(64)  NULL DEFAULT NULL,
    `version`                  VARCHAR(32)  NOT NULL DEFAULT '0.0.1',
    `is_active`                TINYINT(1)   NOT NULL DEFAULT 1,
    `has_list`                 TINYINT(1)   NOT NULL DEFAULT 1,
    `has_grid`                 TINYINT(1)   NOT NULL DEFAULT 1,
    `has_calendar`             TINYINT(1)   NOT NULL DEFAULT 0,
    `has_kanban`               TINYINT(1)   NOT NULL DEFAULT 0,
    `kanban_field_name`        VARCHAR(64)  NULL DEFAULT NULL,
    `has_gantt`                TINYINT(1)   NOT NULL DEFAULT 0,
    `has_line_items`            TINYINT(1)   NOT NULL DEFAULT 0,
    `has_tree`                 TINYINT(1)   NOT NULL DEFAULT 0,
    `has_cards`                TINYINT(1)   NOT NULL DEFAULT 0,
    `default_view`             ENUM('list', 'cards', 'grid', 'calendar', 'kanban', 'gantt', 'tree', 'dashboard')
        NOT NULL DEFAULT 'list',
    `default_create_mode`      ENUM('quick', 'standard') NOT NULL DEFAULT 'standard'
        COMMENT 'Default creation mode (quick or standard)',
    `create_presentation_mode` ENUM('drawer', 'modal', 'popup', 'page') NOT NULL DEFAULT 'page'
        COMMENT 'Default creation presentation (drawer, modal, popup, page)',
    `description`              VARCHAR(255) NULL DEFAULT NULL,
    `table_name`               VARCHAR(64)  NULL DEFAULT NULL,
    `table_alias`              VARCHAR(16)  NULL DEFAULT NULL,
    `primary_key`              VARCHAR(32)  NOT NULL DEFAULT 'id',
    `tier_id`                  INT UNSIGNED     NOT NULL DEFAULT 1
        COMMENT 'Numeric tier identifier from t1_core_tiers',
    `tier`                     VARCHAR(32)  NOT NULL DEFAULT 'panel'
        COMMENT 'Canonical tier slug (panel or workload tier)',
    `is_panel_managed`         TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT '1=Managed per tier from Panel, 0=Single tier',
    `is_control_plane_only`    TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT '1=Restricted strictly to Panel control plane',
    `is_configuration`         TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT '1=Configuration module handled exclusively in Panel',
    `has_nested_set`           TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT '1=Uses nested-set lft/rgt/depth hierarchy rebuild',
    `has_email_thread`         TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT '1=Supports linked email threads and compose drawer',
    `workspace_partial`        VARCHAR(191) NULL DEFAULT NULL
        COMMENT 'Custom Twig partial rendered in tree/configuration workspace',
    `system_key`               VARCHAR(64)  NOT NULL DEFAULT '',
    `allowed_hosts`            JSON         NULL DEFAULT NULL COMMENT 'JSON array of host IDs',
    `assets_json`              LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`assets_json`)),
    `calendar_config_json`     LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`calendar_config_json`)),
    `kanban_config_json`       LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`kanban_config_json`)),
    `cards_config_json`        LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`cards_config_json`)),
    `geocoding_config_json`    LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`geocoding_config_json`)),
    `route_aliases_json`       LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`route_aliases_json`)),
    `process_config_json`      LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`process_config_json`)),
    `view_defaults_json`       LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`view_defaults_json`)),
    `origin`                   VARCHAR(16) NOT NULL DEFAULT 'core' COMMENT 'Catalog row origin',
    `special_access`           TINYINT UNSIGNED NOT NULL DEFAULT 1
        COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`               DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`               DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`               INT UNSIGNED NOT NULL,
    `owner`                    INT UNSIGNED NOT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_module_name_tier`       (`name`, `tier_id`),
    UNIQUE KEY `uk_module_route_tier`      (`route_url`, `tier_id`),
    KEY `idx_module_system_key`            (`system_key`),
    KEY `idx_module_is_panel_managed`      (`is_panel_managed`),
    KEY `idx_module_control_plane_only`    (`is_control_plane_only`),
    KEY `idx_module_is_configuration`      (`is_configuration`),
    KEY `idx_module_tier_id`               (`tier_id`),
    KEY `idx_module_tier`                  (`tier`),
    KEY `idx_module_type`                  (`type`),
    KEY `idx_module_is_active`             (`is_active`),
    KEY `idx_module_created_by`            (`created_by`),
    KEY `idx_module_owner`                 (`owner`),
    KEY `idx_t1_core_module_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `t2_core_module_records` LIKE `t1_core_module_records`;
CREATE TABLE IF NOT EXISTS `t3_core_module_records` LIKE `t1_core_module_records`;
