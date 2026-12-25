-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_field_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_field_records` (
    `id`                INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_id`         INT UNSIGNED  NOT NULL,
    `field_key`         VARCHAR(64)   NOT NULL,
    `name`              VARCHAR(64)   NOT NULL DEFAULT '',
    `status`            VARCHAR(32)   NOT NULL DEFAULT 'active',
    `column_expression` VARCHAR(512)  NOT NULL,
    `label`             VARCHAR(128)  NOT NULL,
    `uitype_id`         INT UNSIGNED  NOT NULL,
    `is_sortable`       TINYINT(1)    NOT NULL DEFAULT 1,
    `is_filterable`     TINYINT(1)    NOT NULL DEFAULT 1,
    `is_mandatory`      TINYINT(1)    NOT NULL DEFAULT 0,
    `is_unique`         TINYINT(1)    NOT NULL DEFAULT 0,
    `is_system`         TINYINT(1)    NOT NULL DEFAULT 0,
    `is_readonly`       TINYINT(1)    NOT NULL DEFAULT 0,
    `is_editable_when_locked` TINYINT(1) NOT NULL DEFAULT 0
        COMMENT 'Whether field remains editable when record is locked by picklist status',
    `is_title`          TINYINT(1)    NOT NULL DEFAULT 0
        COMMENT 'Whether field acts as primary record title and link',
    `is_subtitle`       TINYINT(1)    NOT NULL DEFAULT 0
        COMMENT 'Whether field acts as secondary record subtitle',
    `is_summary`        TINYINT(1)    NOT NULL DEFAULT 0
        COMMENT 'Whether field is displayed on Kanban cards and summary views',
    `icon_class`        VARCHAR(64)   NULL DEFAULT NULL
        COMMENT 'Explicit Bootstrap Icon class override',
    `is_quick_create`   TINYINT(1)    NOT NULL DEFAULT 0
        COMMENT 'Whether field is displayed in quick create mode',
    `is_global_search`  TINYINT(1)    NOT NULL DEFAULT 0
        COMMENT 'Whether field is searchable in global search',
    `sort_order`        INT           NOT NULL DEFAULT 0,
    `section_id`        INT UNSIGNED  NULL DEFAULT NULL,
    `picklist_id`       INT UNSIGNED  NULL DEFAULT NULL,
    `relation_module`   VARCHAR(255)  NULL DEFAULT NULL,
    `relation_table`    VARCHAR(64)   NULL DEFAULT NULL,
    `relation_key`      VARCHAR(64)   NULL DEFAULT NULL,
    `relation_label`    VARCHAR(64)   NULL DEFAULT NULL,
    `relation_display`  VARCHAR(128)  NULL DEFAULT NULL,
    `input_pattern`     VARCHAR(512)  NULL DEFAULT NULL
        COMMENT 'Axis 1: Extended PCRE regex with <:fn:> tokens for input parsing, masking, and validation',
    `ui_widget`         VARCHAR(64)   NULL DEFAULT NULL
        COMMENT 'Axis 2: Visual UI/UX entry assistant key compatible with uitype_id',
    `duplicate_matcher` VARCHAR(64)   NULL DEFAULT NULL
        COMMENT 'Axis 3a: Single-field duplicate normalization/fuzzy strategy key',
    `duplicate_mode`    VARCHAR(16)   NOT NULL DEFAULT 'none'
        COMMENT 'Axis 3b: Live and save-time duplicate policy (none, warn, block)',
    `validation_rules`  JSON          NULL DEFAULT NULL,
    `filter_options`    JSON          NULL DEFAULT NULL,
    `default_value`     VARCHAR(255)  NULL DEFAULT NULL,
    `placeholder`       VARCHAR(128)  NULL DEFAULT NULL,
    `description`       TEXT          NULL DEFAULT NULL
        COMMENT 'HTML formatted field description, help text, or guidance tooltip',
    `hidden_views`      VARCHAR(255)  NULL DEFAULT NULL
        COMMENT 'Comma-separated views where field is hidden (list,create,edit,detail)',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`        DATETIME(6)   NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`        DATETIME(6)   NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`        INT UNSIGNED  NOT NULL,
    `owner`             INT UNSIGNED  NOT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_field_module_key`  (`module_id`, `field_key`),
    KEY `idx_field_module_sort`       (`module_id`, `sort_order`),
    KEY `idx_field_name`              (`name`),
    KEY `idx_field_status`            (`status`),
    KEY `idx_field_mod_sys_sort`      (`module_id`, `is_system`, `sort_order`),
    KEY `idx_field_is_title`          (`module_id`, `is_title`),
    KEY `idx_field_is_summary`        (`module_id`, `is_summary`),
    KEY `idx_field_is_quick_create`   (`module_id`, `is_quick_create`),
    KEY `idx_field_is_global_search`  (`module_id`, `is_global_search`),
    KEY `idx_field_section_id`        (`section_id`),
    KEY `idx_field_uitype_id`         (`uitype_id`),
    KEY `idx_field_picklist_id`       (`picklist_id`),
    KEY `idx_field_created_by`        (`created_by`),
    KEY `idx_field_owner`             (`owner`),
    CONSTRAINT `fk_field_module`     FOREIGN KEY (`module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_field_section`    FOREIGN KEY (`section_id`)
        REFERENCES `p_core_section_records` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_field_uitype`     FOREIGN KEY (`uitype_id`)
        REFERENCES `p_core_uitype_records` (`id`),
    CONSTRAINT `fk_field_picklist`   FOREIGN KEY (`picklist_id`)
        REFERENCES `p_core_picklist_records` (`id`) ON DELETE SET NULL,
    KEY `idx_p_core_field_records_shared` (`is_shared`)
) ENGINE=InnoDB AUTO_INCREMENT=50000 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_field_records` LIKE `p_core_field_records`;
CREATE TABLE IF NOT EXISTS `c_core_field_records` LIKE `p_core_field_records`;
CREATE TABLE IF NOT EXISTS `s_core_field_records` LIKE `p_core_field_records`;

-- ============================================================================
-- Table Structure: p_core_field_dependencies
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_field_dependencies` (
    `id`              INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `module_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `module_name`     VARCHAR(64)      NOT NULL DEFAULT '',
    `source_field`    VARCHAR(64)      NOT NULL,
    `operator`        VARCHAR(32)      NOT NULL DEFAULT 'eq',
    `expected_value`  VARCHAR(255)     NULL DEFAULT NULL,
    `source_value`    VARCHAR(255)     NULL DEFAULT NULL,
    `conditions_json` JSON             NULL DEFAULT NULL,
    `target_field`    VARCHAR(64)      NOT NULL DEFAULT '',
    `action`          VARCHAR(32)      NOT NULL DEFAULT 'show',
    `is_mandatory`    TINYINT(1)       NOT NULL DEFAULT 0,
    `actions_json`    JSON             NULL DEFAULT NULL,
    `mapping_json`    JSON             NULL DEFAULT NULL,
    `is_active`       TINYINT(1)       NOT NULL DEFAULT 1,
    `special_access`  TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`      DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`      DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    KEY `idx_field_dep_mod_id`   (`module_id`, `is_active`, `special_access`),
    KEY `idx_field_dep_mod_name` (`module_name`, `is_active`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_field_dependencies` LIKE `p_core_field_dependencies`;
CREATE TABLE IF NOT EXISTS `c_core_field_dependencies` LIKE `p_core_field_dependencies`;
CREATE TABLE IF NOT EXISTS `s_core_field_dependencies` LIKE `p_core_field_dependencies`;

-- ============================================================================
-- Table Structure: p_core_duplicate_fingerprints (ESR Indexed SHA-256 Tokens)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_duplicate_fingerprints` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_id`      INT UNSIGNED     NOT NULL,
    `record_id`      INT UNSIGNED     NOT NULL,
    `field_key`      VARCHAR(64)      NOT NULL,
    `token_hash`     CHAR(64)         NOT NULL COMMENT 'SHA-256 hex digest of normalized duplicate token',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `updated_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_dup_fp_mod_rec_fld_hash` (`module_id`, `record_id`, `field_key`, `token_hash`),
    KEY `idx_dup_fp_esr_lookup` (`module_id`, `field_key`, `token_hash`, `special_access`),
    KEY `idx_dup_fp_record` (`module_id`, `record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_duplicate_fingerprints` LIKE `p_core_duplicate_fingerprints`;
CREATE TABLE IF NOT EXISTS `c_core_duplicate_fingerprints` LIKE `p_core_duplicate_fingerprints`;
CREATE TABLE IF NOT EXISTS `s_core_duplicate_fingerprints` LIKE `p_core_duplicate_fingerprints`;
