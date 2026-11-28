-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_relation_mm_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_relation_mm_records` (
    `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name`               VARCHAR(64)  NOT NULL,
    `label`              VARCHAR(128) NOT NULL,
    `source_module_ids`  JSON         NOT NULL,
    `target_module_ids`  JSON         NOT NULL,
    `intermediate_table` VARCHAR(64)  NULL DEFAULT NULL,
    `relation_type`      VARCHAR(32)  NOT NULL DEFAULT 'M:M',
    `view_scope`         VARCHAR(32)  NOT NULL DEFAULT 'detail',
    `record_limit`       INT UNSIGNED NOT NULL DEFAULT 20,
    `is_active`          TINYINT(1)   NOT NULL DEFAULT 1,
    `status`             VARCHAR(32)  NOT NULL DEFAULT 'active' COMMENT 'Relation lifecycle status',
    `description`        TEXT         NULL DEFAULT NULL,
    `sort_order`         INT UNSIGNED NOT NULL DEFAULT 10,
    `visible_fields`     JSON         NULL DEFAULT NULL,
    `allowed_actions`    JSON         NULL DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`         DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`         DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`         INT UNSIGNED NOT NULL,
    `owner`              INT UNSIGNED NOT NULL,
    `co_owners`          JSON         NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_relation_mm_name`          (`name`),
    KEY        `idx_relation_mm_view_scope`   (`view_scope`),
    KEY        `idx_relation_mm_is_active`    (`is_active`),
    KEY        `idx_relation_mm_status`       (`status`),
    KEY        `idx_relation_mm_sort_order`   (`sort_order`),
    KEY `idx_relation_mm_special_access` (`special_access`),
    KEY        `idx_relation_mm_created_by`   (`created_by`),
    KEY        `idx_relation_mm_owner`        (`owner`),
    KEY `idx_p_core_relation_mm_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_relation_mm_records` LIKE `p_core_relation_mm_records`;
CREATE TABLE IF NOT EXISTS `c_core_relation_mm_records` LIKE `p_core_relation_mm_records`;
CREATE TABLE IF NOT EXISTS `s_core_relation_mm_records` LIKE `p_core_relation_mm_records`;
