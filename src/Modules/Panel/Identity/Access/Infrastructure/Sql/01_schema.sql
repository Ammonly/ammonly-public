-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Access - Schema (Access Dictionary & Visibility Rules)
-- ============================================================================

-- Table Structure: t1_mod_access_records (Canonical Physical Table)
CREATE TABLE IF NOT EXISTS `t1_mod_access_records` (
  `id`             INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `tier_id`        INT UNSIGNED        NOT NULL DEFAULT 1 COMMENT 'Registered tier ID',
  `name`           VARCHAR(128) NOT NULL,
  `code`           VARCHAR(64) DEFAULT NULL,
  `description`    VARCHAR(255) DEFAULT NULL,
  `is_default`     TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `status`         VARCHAR(32) NOT NULL DEFAULT 'active',
  `special_access` TINYINT(3) UNSIGNED NOT NULL DEFAULT 1,
  `created_at`     DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at`     DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `created_by`     INT(10) UNSIGNED NOT NULL DEFAULT 1,
  `owner`          INT(10) UNSIGNED NOT NULL DEFAULT 1,
  `owner_type`     ENUM('user', 'structure') NOT NULL DEFAULT 'user',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_access_name_tier` (`name`, `tier_id`),
  UNIQUE KEY `uk_access_code_tier` (`code`, `tier_id`),
  KEY `idx_access_status` (`special_access`, `status`),
  KEY `idx_access_default` (`tier_id`, `is_default`, `special_access`),
  KEY `idx_access_tier` (`tier_id`),
  KEY `idx_t1_mod_access_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t1_core_access_modules (Module Access Levels per Access Definition)
CREATE TABLE IF NOT EXISTS `t1_core_access_modules` (
  `id`           INT(10) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `access_id`    INT(10) UNSIGNED NOT NULL DEFAULT 1,
  `module_id`    INT(10) UNSIGNED NOT NULL DEFAULT 0,
  `module_name`  VARCHAR(64) NOT NULL,
  `tier_id`      INT UNSIGNED        NOT NULL DEFAULT 1 COMMENT 'Registered tier ID',
  `access_level` ENUM('public_read', 'public_edit', 'public_delete', 'private') NOT NULL DEFAULT 'private',
  `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `updated_by`   INT(10) UNSIGNED NULL,
  UNIQUE KEY `uk_access_mod_scope` (`access_id`, `tier_id`, `module_name`),
  INDEX `idx_access_mod_name` (`module_name`),
  INDEX `idx_access_mod_tier` (`access_id`, `tier_id`),
  INDEX `idx_access_mod_level` (`access_level`),
  CONSTRAINT `fk_access_mod_access` FOREIGN KEY (`access_id`)
    REFERENCES `t1_mod_access_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t1_core_access_rules (Declarative Record Visibility Rules)
CREATE TABLE IF NOT EXISTS `t1_core_access_rules` (
  `id`                  INT(10) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `access_id`           INT(10) UNSIGNED NOT NULL DEFAULT 1,
  `tier_id`             INT UNSIGNED        NOT NULL DEFAULT 1,
  `module_name`         VARCHAR(64) NOT NULL,
  `rule_type`           ENUM('module_action', 'record_sharing') NOT NULL DEFAULT 'record_sharing',
  `scope_type`          ENUM('subordinates', 'my_structure', 'structure', 'user') NOT NULL DEFAULT 'my_structure',
  `subject_type`        ENUM('user', 'structure') NOT NULL DEFAULT 'user',
  `subject_id`          INT(10) UNSIGNED NOT NULL DEFAULT 0,
  `target_type`         ENUM('user', 'structure', 'all') NOT NULL DEFAULT 'user',
  `target_id`           INT(10) UNSIGNED NOT NULL DEFAULT 0,
  `target_structure_id` INT(10) UNSIGNED NULL DEFAULT NULL,
  `target_user_id`      INT(10) UNSIGNED NULL DEFAULT NULL,
  `can_create`          TINYINT(1) NOT NULL DEFAULT 0,
  `can_read`            TINYINT(1) NOT NULL DEFAULT 1,
  `can_edit`            TINYINT(1) NOT NULL DEFAULT 0,
  `can_delete`          TINYINT(1) NOT NULL DEFAULT 0,
  `is_deny`             TINYINT(1) NOT NULL DEFAULT 0,
  `description`         VARCHAR(255) NULL,
  `created_at`          DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at`          DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `created_by`          INT(10) UNSIGNED NULL,
  INDEX `idx_rule_access_mod` (`access_id`, `module_name`),
  INDEX `idx_rule_tier` (`tier_id`),
  INDEX `idx_rule_scope_type` (`scope_type`),
  INDEX `idx_rule_target_struct` (`target_structure_id`),
  INDEX `idx_rule_target_user` (`target_user_id`),
  INDEX `idx_rule_lookup` (`module_name`, `rule_type`, `subject_type`, `subject_id`),
  INDEX `idx_rule_target` (`module_name`, `target_type`, `target_id`),
  CONSTRAINT `fk_rule_access_id` FOREIGN KEY (`access_id`)
    REFERENCES `t1_mod_access_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: t1_core_access_user_owners (Materialized Fast Lookup per Tier)
CREATE TABLE IF NOT EXISTS `t1_core_access_user_owners` (
  `tier_id`     INT UNSIGNED        NOT NULL DEFAULT 1,
  `user_id`     INT(10) UNSIGNED NOT NULL,
  `module_name` VARCHAR(64) NOT NULL,
  `owner_type`  ENUM('user', 'structure', 'all') NOT NULL DEFAULT 'user',
  `owner_id`    INT(10) UNSIGNED NOT NULL,
  `can_read`    TINYINT(1) NOT NULL DEFAULT 1,
  `can_edit`    TINYINT(1) NOT NULL DEFAULT 0,
  `can_delete`  TINYINT(1) NOT NULL DEFAULT 0,
  `is_deny`     TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`tier_id`, `user_id`, `module_name`, `owner_type`, `owner_id`),
  INDEX `idx_fast_join` (`tier_id`, `module_name`, `user_id`, `owner_type`, `owner_id`, `can_read`, `is_deny`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `t1_mod_access_records_co_owners` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `record_id`    INT UNSIGNED NOT NULL,
  `owner_type`   ENUM('user', 'structure') NOT NULL DEFAULT 'user',
  `user_id`      INT UNSIGNED DEFAULT NULL,
  `structure_id` INT UNSIGNED DEFAULT NULL,
  `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_access_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_access_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_access_co_user` (`user_id`, `record_id`),
  KEY `idx_access_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_access_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `t1_mod_access_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_access_records` LIKE `t1_mod_access_records`;
CREATE TABLE IF NOT EXISTS `t3_mod_access_records` LIKE `t1_mod_access_records`;
CREATE TABLE IF NOT EXISTS `t2_mod_access_records_co_owners` LIKE `t1_mod_access_records_co_owners`;
CREATE TABLE IF NOT EXISTS `t3_mod_access_records_co_owners` LIKE `t1_mod_access_records_co_owners`;
CREATE TABLE IF NOT EXISTS `t2_core_access_modules` LIKE `t1_core_access_modules`;
CREATE TABLE IF NOT EXISTS `t3_core_access_modules` LIKE `t1_core_access_modules`;
CREATE TABLE IF NOT EXISTS `t2_core_access_rules` LIKE `t1_core_access_rules`;
CREATE TABLE IF NOT EXISTS `t3_core_access_rules` LIKE `t1_core_access_rules`;
CREATE TABLE IF NOT EXISTS `t2_core_access_user_owners` LIKE `t1_core_access_user_owners`;
CREATE TABLE IF NOT EXISTS `t3_core_access_user_owners` LIKE `t1_core_access_user_owners`;

-- Default Access Definitions Seeding Per Tier
INSERT INTO `t1_mod_access_records`
(`id`, `tier_id`, `name`, `code`, `description`, `is_default`, `status`, `special_access`,
 `created_by`, `owner`, `owner_type`)
VALUES
(1, 1, 'Full Access (Administrator)', 'admin_full',
 'Unrestricted full access to all control plane records', 1, 'active', 1, 1, 1, 'user'),
(2, 1, 'Standard Access', 'standard',
 'Access to own records and records within own team / organizational unit', 0, 'active', 1, 1, 1, 'user')
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `description` = VALUES(`description`),
 `is_default` = VALUES(`is_default`);

INSERT INTO `t2_mod_access_records`
(`id`, `tier_id`, `name`, `code`, `description`, `is_default`, `status`, `special_access`,
 `created_by`, `owner`, `owner_type`)
VALUES
(1, 2, 'Workspace Full Access', 'admin_full',
 'Unrestricted full access to all workspace business records', 1, 'active', 1, 1, 1, 'user'),
(2, 2, 'Workspace Standard Access', 'standard',
 'Access to own workspace records and records within own department', 0, 'active', 1, 1, 1, 'user')
ON DUPLICATE KEY UPDATE `tier_id` = VALUES(`tier_id`), `name` = VALUES(`name`),
 `description` = VALUES(`description`), `is_default` = VALUES(`is_default`);

INSERT INTO `t3_mod_access_records`
(`id`, `tier_id`, `name`, `code`, `description`, `is_default`, `status`, `special_access`,
 `created_by`, `owner`, `owner_type`)
VALUES
(1, 3, 'CMS Full Access', 'admin_full',
 'Full access to CMS content, catalog, and customer orders', 0, 'active', 1, 1, 1, 'user'),
(2, 3, 'Customer Own Records Access', 'standard',
 'Access strictly to customer own CMS orders, returns, and inquiries', 1, 'active', 1, 1, 1, 'user')
ON DUPLICATE KEY UPDATE `tier_id` = VALUES(`tier_id`), `name` = VALUES(`name`),
 `description` = VALUES(`description`), `is_default` = VALUES(`is_default`);
