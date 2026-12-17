-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Projects - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_projects_records
CREATE TABLE IF NOT EXISTS `c_mod_projects_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `project_name` varchar(255) NOT NULL,
  `project_type` varchar(64) NOT NULL DEFAULT 'implementation',
  `project_status` varchar(32) NOT NULL DEFAULT 'planned',
  `tags` text DEFAULT NULL COMMENT 'JSON array of assigned user tags',
  `priority` varchar(32) NOT NULL DEFAULT 'normal',
  `start_date` date DEFAULT NULL,
  `target_end_date` date DEFAULT NULL,
  `actual_end_date` date DEFAULT NULL,
  `estimated_budget` decimal(15,2) DEFAULT 0.00,
  `project_address` varchar(255) DEFAULT NULL,
  `relation_ref` varchar(128) DEFAULT NULL COMMENT 'Polymorphic ref: companies:id or partners:id',
  `company_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `opportunity_id` int(10) unsigned DEFAULT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `progress` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT 'Aggregated project completion percentage',
  `estimated_hours` decimal(10,2) NOT NULL DEFAULT 0.00,
  `actual_hours` decimal(10,2) NOT NULL DEFAULT 0.00,
  `color` varchar(32) NOT NULL DEFAULT 'primary',
  `description` text DEFAULT NULL,
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_projects_status` (`project_status`),
  KEY `idx_projects_dates` (`start_date`,`target_end_date`),
  KEY `idx_projects_company` (`company_id`),
  KEY `idx_projects_contract` (`contract_id`),
  KEY `idx_projects_opportunity` (`opportunity_id`),
  KEY `idx_projects_parent` (`parent_id`),
  KEY `idx_projects_pinned` (`is_pinned`,`id`),
  KEY `idx_projects_owner` (`owner`),
  KEY `idx_projects_created_by` (`created_by`),
  CONSTRAINT `fk_projects_company`
    FOREIGN KEY (`company_id`) REFERENCES `c_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_projects_contract`
    FOREIGN KEY (`contract_id`) REFERENCES `c_mod_contracts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_projects_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_projects_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_projects_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `c_mod_projects_records` (`id`) ON DELETE SET NULL,
  KEY `idx_c_mod_projects_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_project_stages_records
CREATE TABLE IF NOT EXISTS `c_mod_project_stages_records` (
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
  CONSTRAINT `fk_stages_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_stages_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_stages_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `c_mod_project_stages_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_stages_project`
    FOREIGN KEY (`project_id`) REFERENCES `c_mod_projects_records` (`id`) ON DELETE CASCADE,
  KEY `idx_c_mod_project_stages_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_project_tasks_records
CREATE TABLE IF NOT EXISTS `c_mod_project_tasks_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `task_name` varchar(255) NOT NULL,
  `project_id` int(10) unsigned NOT NULL,
  `stage_id` int(10) unsigned NOT NULL,
  `task_type` varchar(64) NOT NULL DEFAULT 'task',
  `task_status` varchar(32) NOT NULL DEFAULT 'planned',
  `priority` varchar(32) NOT NULL DEFAULT 'normal',
  `internal_number` varchar(64) DEFAULT NULL,
  `parent_task_id` int(10) unsigned DEFAULT NULL,
  `depends_on_task_id` int(10) unsigned DEFAULT NULL,
  `start_date` datetime NOT NULL,
  `end_date` datetime NOT NULL,
  `actual_end_date` datetime DEFAULT NULL,
  `estimated_hours` decimal(8,2) NOT NULL DEFAULT 0.00,
  `actual_hours` decimal(8,2) NOT NULL DEFAULT 0.00,
  `progress` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Completion percentage 0-100',
  `description` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_tasks_project` (`project_id`),
  KEY `idx_tasks_stage` (`stage_id`),
  KEY `idx_tasks_status` (`task_status`),
  KEY `idx_tasks_dates` (`start_date`,`end_date`),
  KEY `idx_tasks_owner` (`owner`),
  KEY `idx_tasks_parent` (`parent_task_id`),
  KEY `idx_tasks_dependency` (`depends_on_task_id`),
  KEY `idx_tasks_created_by` (`created_by`),
  CONSTRAINT `fk_tasks_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_tasks_dependency`
    FOREIGN KEY (`depends_on_task_id`) REFERENCES `c_mod_project_tasks_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_tasks_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_tasks_parent`
    FOREIGN KEY (`parent_task_id`) REFERENCES `c_mod_project_tasks_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_tasks_project` FOREIGN KEY (`project_id`) REFERENCES `c_mod_projects_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tasks_stage`
    FOREIGN KEY (`stage_id`) REFERENCES `c_mod_project_stages_records` (`id`) ON DELETE CASCADE,
  KEY `idx_c_mod_project_tasks_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop a_mod_ views

-- Table: c_mod_projects_records_co_owners
CREATE TABLE IF NOT EXISTS `c_mod_projects_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_prj_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_prj_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_prj_co_user` (`user_id`,`record_id`),
  KEY `idx_prj_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_prj_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_projects_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_project_stages_records_co_owners
CREATE TABLE IF NOT EXISTS `c_mod_project_stages_records_co_owners` (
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
    REFERENCES `c_mod_project_stages_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Table: c_mod_project_tasks_records_co_owners
CREATE TABLE IF NOT EXISTS `c_mod_project_tasks_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tsk_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_tsk_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_tsk_co_user` (`user_id`,`record_id`),
  KEY `idx_tsk_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_tsk_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_project_tasks_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_projects_records_relations
CREATE TABLE IF NOT EXISTS `c_mod_projects_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_c_prj_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_c_prj_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_c_prj_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_projects_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop co_owners compatibility views
