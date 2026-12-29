-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t2_mod_project_tasks_records` (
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
  CONSTRAINT `fk_tasks_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_tasks_dependency`
    FOREIGN KEY (`depends_on_task_id`) REFERENCES `t2_mod_project_tasks_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_tasks_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_tasks_parent`
    FOREIGN KEY (`parent_task_id`) REFERENCES `t2_mod_project_tasks_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_tasks_project` FOREIGN KEY (`project_id`)
    REFERENCES `t2_mod_projects_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tasks_stage`
    FOREIGN KEY (`stage_id`) REFERENCES `t2_mod_project_stages_records` (`id`) ON DELETE CASCADE,
  KEY `idx_t2_mod_project_tasks_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_project_tasks_records_co_owners` (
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
    REFERENCES `t2_mod_project_tasks_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
