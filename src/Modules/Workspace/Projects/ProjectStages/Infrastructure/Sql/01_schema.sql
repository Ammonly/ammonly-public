-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t2_mod_project_stages_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `stage_name` varchar(255) NOT NULL,
  `project_id` int(10) unsigned NOT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `stage_type` varchar(64) NOT NULL DEFAULT 'standard',
  `stage_status` varchar(32) NOT NULL DEFAULT 'planned',
  `priority` varchar(32) NOT NULL DEFAULT 'normal',
  `start_date` date DEFAULT NULL,
  `end_date` date NOT NULL,
  `actual_end_date` date DEFAULT NULL,
  `progress` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Aggregated stage completion percentage',
  `estimated_hours` decimal(10,2) NOT NULL DEFAULT 0.00,
  `actual_hours` decimal(10,2) NOT NULL DEFAULT 0.00,
  `is_milestone` tinyint(1) NOT NULL DEFAULT 0,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `color` varchar(32) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_stages_project` (`project_id`),
  KEY `idx_stages_status` (`stage_status`),
  KEY `idx_stages_dates` (`start_date`,`end_date`),
  KEY `idx_stages_parent` (`parent_id`),
  KEY `idx_stages_owner` (`owner`),
  KEY `idx_stages_created_by` (`created_by`),
  KEY `idx_stages_project_sort` (`project_id`,`sort_order`),
  CONSTRAINT `fk_stages_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_stages_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_stages_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `t2_mod_project_stages_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_stages_project`
    FOREIGN KEY (`project_id`) REFERENCES `t2_mod_projects_records` (`id`) ON DELETE CASCADE,
  KEY `idx_t2_mod_project_stages_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_project_stages_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_stg_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_stg_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_stg_co_user` (`user_id`,`record_id`),
  KEY `idx_stg_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_stg_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_project_stages_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
