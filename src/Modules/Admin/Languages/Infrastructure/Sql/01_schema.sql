-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_language_records (Shared Languages Catalog)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_language_records` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `code`         VARCHAR(12)  NOT NULL,
    `locale`       VARCHAR(32)  NOT NULL DEFAULT 'en_US',
    `name`         VARCHAR(64)  NOT NULL,
    `native_name`  VARCHAR(64)  NOT NULL,
    `direction`    VARCHAR(8)   NOT NULL DEFAULT 'ltr',
    `flag_icon`    VARCHAR(64)  NOT NULL DEFAULT 'bi bi-globe',
    `version`      VARCHAR(32)  NOT NULL DEFAULT '1.0.0',
    `author`       VARCHAR(100) NOT NULL DEFAULT 'Ammonly Team',
    `package_name` VARCHAR(64)  NULL DEFAULT NULL,
    `description`  TEXT         NULL DEFAULT NULL,
    `is_active`    TINYINT(1)   NOT NULL DEFAULT 1,
    `is_default`   TINYINT(1)   NOT NULL DEFAULT 0,
    `status`      VARCHAR(32)  NOT NULL DEFAULT 'active' COMMENT 'Language status',
    `sort_order`    INT UNSIGNED NOT NULL DEFAULT 10,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`    DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`    DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`    INT UNSIGNED NOT NULL DEFAULT 1,
    `owner`         INT UNSIGNED NOT NULL DEFAULT 1,
    `co_owners`     JSON         NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_language_code` (`code`),
    KEY `idx_language_is_active` (`is_active`),
    KEY `idx_language_status` (`status`),
    KEY `idx_language_sort_order` (`sort_order`),
    KEY `idx_language_special_access` (`special_access`),
    KEY `idx_language_created_by` (`created_by`),
    KEY `idx_language_owner` (`owner`),
    KEY `idx_p_core_language_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_language_records` LIKE `p_core_language_records`;
CREATE TABLE IF NOT EXISTS `c_core_language_records` LIKE `p_core_language_records`;
CREATE TABLE IF NOT EXISTS `s_core_language_records` LIKE `p_core_language_records`;
