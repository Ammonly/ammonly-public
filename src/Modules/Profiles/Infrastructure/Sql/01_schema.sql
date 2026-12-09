-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Profiles - Schema (Part 1)
-- Physical Multi-Tier Permission Profile Tables Isolated Per Tier
-- ============================================================================

-- Canonical Physical Table: p_mod_profiles_records (Platform Tier 1 Control Plane)
CREATE TABLE IF NOT EXISTS `p_mod_profiles_records` (
  `id`             int(10) unsigned NOT NULL AUTO_INCREMENT,
  `tier_id`        tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '1=panel, 2=helpdesk, 3=crm, 4=shop',
  `name`           varchar(128) NOT NULL,
  `code`           varchar(64) DEFAULT NULL,
  `description`    varchar(255) DEFAULT NULL,
  `is_default`     tinyint(1) unsigned NOT NULL DEFAULT 0,
  `app_profile`    enum('admin','user') NOT NULL DEFAULT 'admin',
  `require_mfa`    tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Enforce mandatory MFA enrollment for profile members',
  `status`         varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Profile status (active, inactive)',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at`     datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at`     datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by`     int(10) unsigned NOT NULL DEFAULT 1,
  `owner`          int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_profiles_name_tier` (`name`, `tier_id`),
  UNIQUE KEY `uk_profiles_code_tier` (`code`, `tier_id`),
  KEY `idx_profiles_status` (`special_access`,`status`),
  KEY `idx_profiles_default` (`tier_id`,`is_default`,`special_access`),
  KEY `idx_profiles_tier` (`tier_id`),
  KEY `idx_profiles_created_by` (`created_by`),
  KEY `idx_profiles_owner` (`owner`),
  KEY `idx_profiles_app_profile` (`app_profile`),
  KEY `idx_p_mod_profiles_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Canonical Physical Table: p_core_profile_modules (Tier-Scoped Functional Permissions)
CREATE TABLE IF NOT EXISTS `p_core_profile_modules` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `profile_id`  INT UNSIGNED NOT NULL,
  `module_id`   INT UNSIGNED NOT NULL DEFAULT 0,
  `module_name` VARCHAR(64)  NOT NULL,
  `tier_id`     TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=panel, 2=helpdesk, 3=crm, 4=shop',
  `can_view`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'View / list module',
  `can_create`  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Create records in module',
  `can_edit`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Edit records in module',
  `can_delete`  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Delete records in module',
  `can_export`  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Export data from module',
  `can_import`  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Import data into module',
  `mfa_create`  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Require 5-min MFA step-up for record creation',
  `mfa_edit`    TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Require 5-min MFA step-up for record updates',
  `mfa_delete`  TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Require 5-min MFA step-up for record deletion',
  `created_at`  DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at`  DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  UNIQUE KEY `uk_prof_mod_tier` (`profile_id`, `tier_id`, `module_name`),
  INDEX `idx_prof_mod_tier` (`profile_id`, `tier_id`),
  INDEX `idx_prof_mod_name` (`module_name`),
  CONSTRAINT `fk_prof_mod_profile` FOREIGN KEY (`profile_id`)
      REFERENCES `p_mod_profiles_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Canonical Physical Table: p_core_profile_fields (Tier-Scoped Field-Level Permissions)
CREATE TABLE IF NOT EXISTS `p_core_profile_fields` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `profile_id`  INT UNSIGNED NOT NULL,
  `module_id`   INT UNSIGNED NOT NULL DEFAULT 0,
  `module_name` VARCHAR(64)  NOT NULL,
  `tier_id`     TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `field_key`   VARCHAR(64)  NOT NULL,
  `permission`  ENUM('edit', 'view', 'hide') NOT NULL DEFAULT 'edit'
      COMMENT 'edit=Read/Write, view=Read Only, hide=Hidden',
  `created_at`  DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at`  DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  UNIQUE KEY `uk_prof_fld_tier` (`profile_id`, `tier_id`, `module_name`, `field_key`),
  INDEX `idx_prof_fld_lookup` (`profile_id`, `module_name`),
  INDEX `idx_prof_fld_tier` (`profile_id`, `tier_id`),
  CONSTRAINT `fk_prof_fld_profile` FOREIGN KEY (`profile_id`)
      REFERENCES `p_mod_profiles_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Canonical Physical Table: p_core_profile_actions (Tier-Scoped Action Permissions)
CREATE TABLE IF NOT EXISTS `p_core_profile_actions` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `profile_id`   INT UNSIGNED NOT NULL,
  `tier_id`      TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `module_name`  VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Empty string for global / other section actions',
  `action_name`  VARCHAR(64) NOT NULL,
  `is_permitted` TINYINT(1)  NOT NULL DEFAULT 0,
  `require_mfa`  TINYINT(1)  NOT NULL DEFAULT 0 COMMENT 'Require 5-min MFA step-up for action execution',
  `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  UNIQUE KEY `uk_prof_act_tier` (`profile_id`, `tier_id`, `module_name`, `action_name`),
  INDEX `idx_prof_act_lookup` (`profile_id`, `action_name`),
  INDEX `idx_prof_act_module` (`module_name`),
  INDEX `idx_prof_act_tier` (`profile_id`, `tier_id`),
  CONSTRAINT `fk_prof_act_profile` FOREIGN KEY (`profile_id`)
      REFERENCES `p_mod_profiles_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Multi-Tier Physical Tables: Profiles Records
CREATE TABLE IF NOT EXISTS `h_mod_profiles_records` LIKE `p_mod_profiles_records`;
CREATE TABLE IF NOT EXISTS `c_mod_profiles_records` LIKE `p_mod_profiles_records`;
CREATE TABLE IF NOT EXISTS `s_mod_profiles_records` LIKE `p_mod_profiles_records`;

-- Multi-Tier Physical Tables: Profile Modules
CREATE TABLE IF NOT EXISTS `h_core_profile_modules` LIKE `p_core_profile_modules`;
CREATE TABLE IF NOT EXISTS `c_core_profile_modules` LIKE `p_core_profile_modules`;
CREATE TABLE IF NOT EXISTS `s_core_profile_modules` LIKE `p_core_profile_modules`;

-- Multi-Tier Physical Tables: Profile Fields
CREATE TABLE IF NOT EXISTS `h_core_profile_fields` LIKE `p_core_profile_fields`;
CREATE TABLE IF NOT EXISTS `c_core_profile_fields` LIKE `p_core_profile_fields`;
CREATE TABLE IF NOT EXISTS `s_core_profile_fields` LIKE `p_core_profile_fields`;

-- Multi-Tier Physical Tables: Profile Actions
CREATE TABLE IF NOT EXISTS `h_core_profile_actions` LIKE `p_core_profile_actions`;
CREATE TABLE IF NOT EXISTS `c_core_profile_actions` LIKE `p_core_profile_actions`;
CREATE TABLE IF NOT EXISTS `s_core_profile_actions` LIKE `p_core_profile_actions`;
