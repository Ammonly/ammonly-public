-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/ProcessTargets - Physical DDL (Module 109)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_process_targets_records` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `target_code` VARCHAR(32) NULL,
  `name` VARCHAR(180) NOT NULL,
  `target_module` VARCHAR(64) NOT NULL,
  `metric_type` VARCHAR(24) NOT NULL DEFAULT 'sum_field',
  `metric_field` VARCHAR(64) NULL DEFAULT NULL,
  `qualification_stage_category` VARCHAR(24) NOT NULL DEFAULT 'won',
  `period_type` VARCHAR(24) NOT NULL DEFAULT 'monthly',
  `period_start` DATE NOT NULL,
  `period_end` DATE NOT NULL,
  `target_value` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `currency` VARCHAR(8) NOT NULL DEFAULT 'PLN',
  `assignee_user_id` INT UNSIGNED NULL DEFAULT NULL,
  `structure_id` INT UNSIGNED NULL DEFAULT NULL,
  `notes` TEXT NULL,
  `owner` INT UNSIGNED NOT NULL DEFAULT 1,
  `co_owners` TEXT NULL,
  `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  INDEX `idx_ptg_module_access_period` (`target_module`, `special_access`, `period_start`, `period_end`),
  INDEX `idx_ptg_assignee_access` (`assignee_user_id`, `special_access`),
  INDEX `idx_ptg_owner_access` (`owner`, `special_access`),
  KEY `idx_c_mod_process_targets_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_process_targets_records` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `target_code` VARCHAR(32) NULL,
  `name` VARCHAR(180) NOT NULL,
  `target_module` VARCHAR(64) NOT NULL,
  `metric_type` VARCHAR(24) NOT NULL DEFAULT 'count_records',
  `metric_field` VARCHAR(64) NULL DEFAULT NULL,
  `qualification_stage_category` VARCHAR(24) NOT NULL DEFAULT 'won',
  `period_type` VARCHAR(24) NOT NULL DEFAULT 'monthly',
  `period_start` DATE NOT NULL,
  `period_end` DATE NOT NULL,
  `target_value` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `currency` VARCHAR(8) NOT NULL DEFAULT 'PLN',
  `assignee_user_id` INT UNSIGNED NULL DEFAULT NULL,
  `structure_id` INT UNSIGNED NULL DEFAULT NULL,
  `company_id` INT UNSIGNED NULL DEFAULT NULL,
  `notes` TEXT NULL,
  `owner` INT UNSIGNED NOT NULL DEFAULT 1,
  `co_owners` TEXT NULL,
  `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  INDEX `idx_h_ptg_module_access_period` (`target_module`, `special_access`, `period_start`, `period_end`),
  INDEX `idx_h_ptg_assignee_access` (`assignee_user_id`, `special_access`),
  INDEX `idx_h_ptg_owner_access` (`owner`, `special_access`),
  KEY `idx_h_process_targets_company` (`company_id`, `special_access`),
  KEY `idx_h_mod_process_targets_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
