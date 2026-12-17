-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_picklist_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_picklist_records` (
    `id`          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_id`   INT UNSIGNED  NOT NULL,
    `name`        VARCHAR(64)   NOT NULL,
    `label`       VARCHAR(128)  NOT NULL,
    `description` VARCHAR(255)  NULL DEFAULT NULL,
    `is_active`   TINYINT(1)    NOT NULL DEFAULT 1,
    `is_system`   TINYINT(1)    NOT NULL DEFAULT 0,
    `status`      VARCHAR(32)   NOT NULL DEFAULT 'active' COMMENT 'Picklist lifecycle status',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`  DATETIME(6)   NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`  DATETIME(6)   NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`  INT UNSIGNED  NOT NULL,
    `owner`       INT UNSIGNED  NOT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_picklist_module_name` (`module_id`, `name`),
    KEY `idx_picklist_module_id`        (`module_id`),
    KEY `idx_picklist_is_active`        (`is_active`),
    KEY `idx_picklist_status`           (`status`),
    KEY `idx_picklist_created_by`       (`created_by`),
    KEY `idx_picklist_owner`            (`owner`),
    CONSTRAINT `fk_picklist_module`     FOREIGN KEY (`module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    KEY `idx_p_core_picklist_records_shared` (`is_shared`)
) ENGINE=InnoDB AUTO_INCREMENT=1000000 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_picklist_records` LIKE `p_core_picklist_records`;
CREATE TABLE IF NOT EXISTS `c_core_picklist_records` LIKE `p_core_picklist_records`;
CREATE TABLE IF NOT EXISTS `s_core_picklist_records` LIKE `p_core_picklist_records`;

-- ============================================================================
-- Table Structure: p_core_picklist_value_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_picklist_value_records` (
    `id`          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `picklist_id` INT UNSIGNED  NOT NULL,
    `value`       VARCHAR(64)   NOT NULL,
    `short_code`  VARCHAR(32)   NULL DEFAULT NULL,
    `label`       VARCHAR(128)  NOT NULL,
    `sort_order`  INT           NOT NULL DEFAULT 0,
    `color`       VARCHAR(32)   NULL DEFAULT NULL,
    `icon_class`  VARCHAR(64)   NULL DEFAULT NULL,
    `stage_category` VARCHAR(16) NOT NULL DEFAULT 'open'
        COMMENT 'open | won | lost | cancelled | on_hold',
    `default_probability` TINYINT UNSIGNED NULL DEFAULT NULL
        COMMENT 'Default stage win/completion probability 0..100',
    `sla_max_hours` INT UNSIGNED NULL DEFAULT NULL
        COMMENT 'Maximum dwell time in hours before SLA stagnation warning',
    `requires_reason_picklist_id` INT UNSIGNED NULL DEFAULT NULL
        COMMENT 'Optional picklist ID required when transitioning into this stage',
    `followup_preset_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`followup_preset_json`)),
    `meta_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`meta_json`)),
    `stage_hint`  VARCHAR(500)  NULL DEFAULT NULL,
    `locks_record_edit` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0
        COMMENT 'Blocks record edits, line-item mutations, and deletion while active',
    `is_lock_irreversible` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0
        COMMENT 'Blocks transitioning out of this status once persisted',
    `required_transition_action` VARCHAR(64) NULL DEFAULT NULL
        COMMENT 'Optional CBAC action capability required to enter this status',
    `unlock_action` VARCHAR(64) NULL DEFAULT NULL
        COMMENT 'Optional CBAC action capability required to exit this locked status',
    `lock_exempt_fields_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`lock_exempt_fields_json`)),
    `is_default`        TINYINT(1)    NOT NULL DEFAULT 0,
    `is_editable`       TINYINT(1)    NOT NULL DEFAULT 1,
    `is_active`         TINYINT(1)    NOT NULL DEFAULT 1,
    `is_pending_delete` TINYINT(1)    NOT NULL DEFAULT 0,
    `created_at`        DATETIME(6)   NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`  DATETIME(6)   NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`  INT UNSIGNED  NOT NULL,
    `owner`       INT UNSIGNED  NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_picklist_val_code`   (`picklist_id`, `value`),
    KEY `idx_picklist_val_sort`         (`picklist_id`, `sort_order`),
    KEY `idx_picklist_val_active_sort`  (`picklist_id`, `is_active`, `sort_order`),
    KEY `idx_picklist_val_stage_cat`    (`picklist_id`, `stage_category`),
    KEY `idx_picklist_val_editable`     (`picklist_id`, `is_editable`),
    KEY `idx_picklist_val_active`       (`picklist_id`, `is_active`),
    KEY `idx_picklist_val_created_by`   (`created_by`),
    KEY `idx_picklist_val_owner`        (`owner`),
    CONSTRAINT `fk_picklist_val_parent` FOREIGN KEY (`picklist_id`)
        REFERENCES `p_core_picklist_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=100000000 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_picklist_value_records` LIKE `p_core_picklist_value_records`;
CREATE TABLE IF NOT EXISTS `c_core_picklist_value_records` LIKE `p_core_picklist_value_records`;
CREATE TABLE IF NOT EXISTS `s_core_picklist_value_records` LIKE `p_core_picklist_value_records`;

-- ============================================================================
-- Table Structure: p_core_picklist_dependencies
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_picklist_dependencies` (
    `id`              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `module_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `module_name`     VARCHAR(64)      NOT NULL DEFAULT '',
    `source_field`    VARCHAR(64)      NOT NULL,
    `operator`        VARCHAR(32)      NOT NULL DEFAULT 'eq',
    `expected_value`  VARCHAR(255)     NULL DEFAULT NULL,
    `source_value`    VARCHAR(255)     NULL DEFAULT NULL,
    `conditions_json` JSON             NULL DEFAULT NULL,
    `target_field`    VARCHAR(64)      NOT NULL DEFAULT '',
    `action`          VARCHAR(32)      NOT NULL DEFAULT 'filter',
    `is_mandatory`    TINYINT(1)       NOT NULL DEFAULT 0,
    `actions_json`    JSON             NULL DEFAULT NULL,
    `mapping_json`    JSON             NULL DEFAULT NULL,
    `is_active`       TINYINT(1)       NOT NULL DEFAULT 1,
    `special_access`  TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`      DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`      DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    KEY `idx_picklist_dep_mod_id`   (`module_id`, `is_active`, `special_access`),
    KEY `idx_picklist_dep_mod_name` (`module_name`, `is_active`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_picklist_dependencies` LIKE `p_core_picklist_dependencies`;
CREATE TABLE IF NOT EXISTS `c_core_picklist_dependencies` LIKE `p_core_picklist_dependencies`;
CREATE TABLE IF NOT EXISTS `s_core_picklist_dependencies` LIKE `p_core_picklist_dependencies`;
