-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/RecordViews (#1083) - Multi-Tier Schema (DDL)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_record_view_records` (
    `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `view_code`             VARCHAR(64)  NOT NULL,
    `target_module`         VARCHAR(64)  NOT NULL,
    `slug`                  VARCHAR(64)  NOT NULL,
    `label`                 VARCHAR(128) NOT NULL,
    `icon_class`            VARCHAR(64)  NOT NULL DEFAULT 'bi bi-columns-gap',
    `view_kind`             VARCHAR(24)  NOT NULL DEFAULT 'preset' COMMENT 'preset | custom',
    `provider_key`          VARCHAR(64)  NULL DEFAULT NULL,
    `template_path`         VARCHAR(191) NULL DEFAULT NULL,
    `required_action`       VARCHAR(64)  NULL DEFAULT NULL,
    `config_json`           LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`config_json`)),
    `visibility_conditions` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL
        CHECK (json_valid(`visibility_conditions`)),
    `view_access`           VARCHAR(255) NOT NULL DEFAULT 'authenticated',
    `allowed_profile_ids`   JSON DEFAULT NULL,
    `allowed_access_ids`    JSON DEFAULT NULL,
    `description`           VARCHAR(255) NULL DEFAULT NULL,
    `is_default`            TINYINT(1)   NOT NULL DEFAULT 0,
    `sort_order`            INT          NOT NULL DEFAULT 10,
    `special_access`        TINYINT UNSIGNED NOT NULL DEFAULT 1
        COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`            DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`            DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`            INT UNSIGNED NOT NULL DEFAULT 1,
    `owner`                 INT UNSIGNED NOT NULL DEFAULT 1,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_rec_view_code`     (`view_code`),
    UNIQUE KEY `uk_rec_view_mod_slug` (`target_module`, `slug`),
    KEY        `idx_rec_view_lookup`  (`target_module`, `special_access`, `sort_order`),
    KEY        `idx_rec_view_kind`    (`view_kind`, `special_access`),
    KEY        `idx_rec_view_owner`   (`owner`),
    KEY        `idx_rec_view_creator` (`created_by`),
    KEY `idx_p_core_record_view_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_record_view_records` LIKE `p_core_record_view_records`;
CREATE TABLE IF NOT EXISTS `c_core_record_view_records` LIKE `p_core_record_view_records`;
CREATE TABLE IF NOT EXISTS `s_core_record_view_records` LIKE `p_core_record_view_records`;
