-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Campaigns - Database Schema (CRM Tier 3: Module 105)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_campaigns_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `campaign_no` VARCHAR(60) DEFAULT NULL,
  `name` VARCHAR(191) NOT NULL,
  `public_name` VARCHAR(191) DEFAULT NULL,
  `campaign_category` VARCHAR(32) NOT NULL DEFAULT 'newsletter',
  `campaign_status` VARCHAR(32) NOT NULL DEFAULT 'draft',
  `start_date` DATE DEFAULT NULL,
  `end_date` DATE DEFAULT NULL,
  `goal_summary` VARCHAR(255) DEFAULT NULL,
  `target_contacts_goal` INT UNSIGNED DEFAULT NULL,
  `expected_conversion_rate` DECIMAL(5,2) DEFAULT NULL,
  `currency` VARCHAR(10) DEFAULT NULL,
  `budget_planned` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `actual_cost` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `expected_revenue` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `tags` TEXT DEFAULT NULL,
  `target_audience` TEXT DEFAULT NULL,
  `description` TEXT DEFAULT NULL,
  `is_pinned` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
  `owner` INT UNSIGNED NOT NULL DEFAULT 1,
  `shared_with` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`shared_with` IS NULL OR json_valid(`shared_with`)),
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cmpg_campaign_no` (`campaign_no`),
  UNIQUE KEY `uk_cmpg_public_name` (`public_name`),
  KEY `idx_cmpg_cat_status_access` (`campaign_category`, `campaign_status`, `special_access`),
  KEY `idx_cmpg_status_access_created` (`campaign_status`, `special_access`, `created_at`),
  KEY `idx_cmpg_owner_access` (`owner`, `special_access`),
  KEY `idx_cmpg_created_by` (`created_by`),
  KEY `idx_c_mod_campaigns_records_shared` (`is_shared`),
  CONSTRAINT `fk_cmpg_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_cmpg_owner`
    FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_campaigns_records_co_owners` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `record_id` INT UNSIGNED NOT NULL,
  `owner_type` ENUM('user','structure') NOT NULL DEFAULT 'user',
  `user_id` INT UNSIGNED DEFAULT NULL,
  `structure_id` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cmpg_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_cmpg_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_cmpg_co_user` (`user_id`, `record_id`),
  KEY `idx_cmpg_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_cmpg_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `c_mod_campaigns_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_rel_campaigns_contacts_records` (
  `campaign_id` INT UNSIGNED NOT NULL,
  `contact_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`campaign_id`, `contact_id`),
  KEY `idx_rel_cmpg_cnt_contact` (`contact_id`, `campaign_id`),
  CONSTRAINT `fk_rel_cmpg_cnt_campaign`
    FOREIGN KEY (`campaign_id`) REFERENCES `c_mod_campaigns_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_cmpg_cnt_contact`
    FOREIGN KEY (`contact_id`) REFERENCES `c_mod_contacts_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
