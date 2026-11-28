-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_tag_records
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_tag_records` (
    `id`             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `module_id`      INT UNSIGNED     NOT NULL,
    `name`           VARCHAR(64)      NOT NULL,
    `label`          VARCHAR(128)     NOT NULL,
    `description`    VARCHAR(255)     NULL DEFAULT NULL,
    `is_system`      TINYINT(1)       NOT NULL DEFAULT 0,
    `status`         VARCHAR(32)      NOT NULL DEFAULT 'active' COMMENT 'Tag group lifecycle status',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED     NOT NULL DEFAULT 1,
    `owner`          INT UNSIGNED     NOT NULL DEFAULT 1,
    `co_owners`      JSON             NULL DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_tag_module_name` (`module_id`, `name`),
    KEY `idx_tag_module_id`         (`module_id`),
    KEY `idx_tag_status`            (`status`),
    KEY `idx_tag_special_access`    (`special_access`),
    KEY `idx_tag_created_by`        (`created_by`),
    KEY `idx_tag_owner`             (`owner`),
    CONSTRAINT `fk_tag_module` FOREIGN KEY (`module_id`)
        REFERENCES `p_core_module_records` (`id`) ON DELETE CASCADE,
    KEY `idx_p_core_tag_records_shared` (`is_shared`)
) ENGINE=InnoDB AUTO_INCREMENT=100 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_tag_records` LIKE `p_core_tag_records`;
CREATE TABLE IF NOT EXISTS `c_core_tag_records` LIKE `p_core_tag_records`;
CREATE TABLE IF NOT EXISTS `s_core_tag_records` LIKE `p_core_tag_records`;

-- ============================================================================
-- Table Structure: p_core_tag_value_records (Single Unique Tag Entity per Module/Group)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_tag_value_records` (
    `id`             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `tag_group_id`   INT UNSIGNED     NOT NULL,
    `module_id`      INT UNSIGNED     NOT NULL,
    `value`          VARCHAR(64)      NOT NULL,
    `label`          VARCHAR(128)     NOT NULL,
    `color`          VARCHAR(32)      NULL DEFAULT 'blue',
    `sort_order`     INT              NOT NULL DEFAULT 0,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/Blocked, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED     NOT NULL DEFAULT 1 COMMENT 'User ID who created this tag',
    `owner`          INT UNSIGNED     NOT NULL DEFAULT 1,
    `co_owners`      JSON             NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_tag_val_group_code` (`tag_group_id`, `value`),
    KEY `idx_tag_val_module_access`    (`module_id`, `special_access`, `sort_order`),
    KEY `idx_tag_val_group_sort`       (`tag_group_id`, `sort_order`),
    KEY `idx_tag_val_label`            (`label`),
    KEY `idx_tag_val_value`            (`value`),
    KEY `idx_tag_val_created_by`       (`created_by`),
    KEY `idx_tag_val_owner`            (`owner`),
    CONSTRAINT `fk_tag_val_parent` FOREIGN KEY (`tag_group_id`)
        REFERENCES `p_core_tag_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=1000 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Multi-Tier Architecture
CREATE TABLE IF NOT EXISTS `h_core_tag_value_records` LIKE `p_core_tag_value_records`;
CREATE TABLE IF NOT EXISTS `c_core_tag_value_records` LIKE `p_core_tag_value_records`;
CREATE TABLE IF NOT EXISTS `s_core_tag_value_records` LIKE `p_core_tag_value_records`;

-- ============================================================================
-- Per-Module Relational Tag Assignment Tables (record_id INT <-> tag_id INT)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_companies_tags` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id`  INT UNSIGNED NOT NULL COMMENT 'FK to mod_companies_records.id',
    `tag_id`     INT UNSIGNED NOT NULL COMMENT 'FK to core_tag_value_records.id',
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_companies_record_tag` (`record_id`, `tag_id`),
    KEY `idx_companies_tag_record`       (`tag_id`, `record_id`),
    KEY `idx_companies_record_id`        (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_companies_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `c_mod_companies_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `s_mod_companies_tags` LIKE `p_mod_companies_tags`;

CREATE TABLE IF NOT EXISTS `p_mod_contacts_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `h_mod_contacts_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `c_mod_contacts_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `s_mod_contacts_tags` LIKE `p_mod_companies_tags`;

CREATE TABLE IF NOT EXISTS `p_mod_partners_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `h_mod_partners_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `c_mod_partners_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `s_mod_partners_tags` LIKE `p_mod_companies_tags`;

CREATE TABLE IF NOT EXISTS `p_mod_tickets_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `h_mod_tickets_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `c_mod_tickets_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `s_mod_tickets_tags` LIKE `p_mod_companies_tags`;

CREATE TABLE IF NOT EXISTS `p_mod_opportunities_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `h_mod_opportunities_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `c_mod_opportunities_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `s_mod_opportunities_tags` LIKE `p_mod_companies_tags`;

CREATE TABLE IF NOT EXISTS `p_mod_projects_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `h_mod_projects_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `c_mod_projects_tags` LIKE `p_mod_companies_tags`;
CREATE TABLE IF NOT EXISTS `s_mod_projects_tags` LIKE `p_mod_companies_tags`;
