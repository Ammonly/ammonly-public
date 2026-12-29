-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: t1_core_uitype_records (Shared UI Types Catalog)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_core_uitype_records` (
    `id` INT UNSIGNED NOT NULL,
    `category` VARCHAR(64) NOT NULL DEFAULT 'textual',
    `name` VARCHAR(64) NOT NULL,
    `label` VARCHAR(128) NOT NULL,
    `validation_path` VARCHAR(255) NULL DEFAULT NULL,
    `form_render_path` VARCHAR(255) NULL DEFAULT NULL,
    `search_render_path` VARCHAR(255) NULL DEFAULT NULL,
    `db_type` VARCHAR(64) NOT NULL,
    `example` VARCHAR(255) NULL DEFAULT NULL,
    `description` VARCHAR(255) NULL DEFAULT NULL,
    `icon_class` VARCHAR(64) NULL DEFAULT NULL,
    `is_searchable_type` TINYINT(1) NOT NULL DEFAULT 0,
    `supports_placeholder` TINYINT(1) NOT NULL DEFAULT 1,
    `owner_module` VARCHAR(64) NULL DEFAULT NULL COMMENT 'Owning module slug (NULL = core platform)',
    `status` VARCHAR(32) NOT NULL DEFAULT 'active' COMMENT 'UIType status',
    `origin`         VARCHAR(16) NOT NULL DEFAULT 'core' COMMENT 'Catalog row origin',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `owner` INT UNSIGNED NOT NULL DEFAULT 1,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_uitype_name` (`name`),
    KEY `idx_uitype_category` (`category`),
    KEY `idx_uitype_status` (`status`),
    KEY `idx_uitype_created_by` (`created_by`),
    KEY `idx_uitype_owner` (`owner`),
    KEY `idx_t1_core_uitype_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `t2_core_uitype_records` LIKE `t1_core_uitype_records`;
CREATE TABLE IF NOT EXISTS `t3_core_uitype_records` LIKE `t1_core_uitype_records`;
