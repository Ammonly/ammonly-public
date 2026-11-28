-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: DataMapping - Schema DDL
-- Table: p_core_data_mapping_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_data_mapping_records` (
    `id`                         INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `source_module_id`           INT UNSIGNED     NOT NULL COMMENT 'Source module ID',
    `target_module_id`           INT UNSIGNED     NOT NULL COMMENT 'Target module ID',
    `source_module_name`         VARCHAR(64)      NULL DEFAULT NULL,
    `target_module_name`         VARCHAR(64)      NULL DEFAULT NULL,
    `action_code`                VARCHAR(64)      NULL DEFAULT NULL,
    `duplicate_guard_field`      VARCHAR(64)      NULL DEFAULT NULL,
    `copy_inventory_items`       TINYINT(1)       NOT NULL DEFAULT 0,
    `default_target_values_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`default_target_values_json`)),
    `source_post_update_json`    LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`source_post_update_json`)),
    `mapping_name`               VARCHAR(128)     NOT NULL COMMENT 'Human-readable mapping name',
    `mapping_rules`              JSON             NOT NULL COMMENT 'JSON array of mapping rules',
    `is_active`                  TINYINT(1)       NOT NULL DEFAULT 1,
    `special_access`             TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at`                 DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`                 DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`                 INT UNSIGNED     NOT NULL,
    `owner`                      INT UNSIGNED     NOT NULL,
    `co_owners` JSON DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_data_mapping_pair` (`source_module_id`, `target_module_id`),
    KEY `idx_data_mapping_names` (`source_module_name`, `target_module_name`),
    KEY `idx_data_mapping_source` (`source_module_id`),
    KEY `idx_data_mapping_target` (`target_module_id`),
    CONSTRAINT `fk_data_mapping_source` FOREIGN KEY (`source_module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_data_mapping_target` FOREIGN KEY (`target_module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_data_mapping_created_by` FOREIGN KEY (`created_by`)
        REFERENCES `p_mod_users_records` (`id`),
    CONSTRAINT `fk_data_mapping_owner` FOREIGN KEY (`owner`)
        REFERENCES `p_mod_users_records` (`id`),
    KEY `idx_p_core_data_mapping_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Physical Tables for Data Mapping
CREATE TABLE IF NOT EXISTS `h_core_data_mapping_records` LIKE `p_core_data_mapping_records`;
CREATE TABLE IF NOT EXISTS `c_core_data_mapping_records` LIKE `p_core_data_mapping_records`;
CREATE TABLE IF NOT EXISTS `s_core_data_mapping_records` LIKE `p_core_data_mapping_records`;
