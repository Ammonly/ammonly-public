-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: WorkTime - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_work_time_records
CREATE TABLE IF NOT EXISTS `c_mod_work_time_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `work_time_no` varchar(64) DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'pending' COMMENT 'pending, accepted, rejected',
  `work_time_type` varchar(32) NOT NULL DEFAULT 'work',
  `billing_status` varchar(32) NOT NULL DEFAULT 'unbilled',
  `event_type` varchar(32) NOT NULL DEFAULT 'work',
  `start_date` datetime NOT NULL,
  `end_date` datetime NOT NULL,
  `is_all_day` tinyint(1) NOT NULL DEFAULT 0,
  `duration_hours` decimal(8,2) NOT NULL DEFAULT 0.00,
  `duration_minutes` int(10) unsigned NOT NULL DEFAULT 0,
  `rate_multiplier` decimal(5,2) NOT NULL DEFAULT 1.00,
  `currency` varchar(16) NOT NULL DEFAULT 'PLN',
  `approved_by` int(10) unsigned DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `color` varchar(32) NOT NULL DEFAULT 'primary',
  `priority` varchar(32) NOT NULL DEFAULT 'normal',
  `location` varchar(255) DEFAULT NULL,
  `meeting_url` varchar(255) DEFAULT NULL,
  `company_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: companies:id or partners:id',
  `related_party_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: companies, partners, contacts',
  `company_id` int(10) unsigned DEFAULT NULL,
  `partner_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `process_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: projects:id or contracts:id',
  `project_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `subprocess_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: tickets:id, project_tasks:id',
  `stage_id` int(10) unsigned DEFAULT NULL,
  `task_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `sub_subprocess_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic 2nd level: project_tasks:id',
  `is_billable` tinyint(1) NOT NULL DEFAULT 1,
  `hourly_rate` decimal(15,2) DEFAULT NULL,
  `total_amount` decimal(15,2) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_work_time_dates` (`start_date`,`end_date`),
  KEY `idx_work_time_owner_dates` (`owner`,`start_date`),
  KEY `idx_work_time_status` (`status`),
  KEY `idx_work_time_project` (`project_id`),
  KEY `idx_work_time_stage` (`stage_id`),
  KEY `idx_work_time_task` (`task_id`),
  KEY `idx_work_time_company` (`company_id`),
  KEY `idx_work_time_partner` (`partner_id`),
  KEY `idx_work_time_contact` (`contact_id`),
  KEY `idx_work_time_related_party` (`related_party_ref`),
  KEY `idx_work_time_process` (`process_ref`),
  KEY `idx_work_time_subprocess` (`subprocess_ref`),
  KEY `idx_work_time_contract` (`contract_id`),
  KEY `idx_work_time_ticket` (`ticket_id`),
  KEY `idx_work_time_owner` (`owner`),
  KEY `idx_work_time_created_by` (`created_by`),
  CONSTRAINT `fk_work_time_company`
    FOREIGN KEY (`company_id`) REFERENCES `c_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_work_time_contact`
    FOREIGN KEY (`contact_id`) REFERENCES `c_mod_contacts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_work_time_contract`
    FOREIGN KEY (`contract_id`) REFERENCES `c_mod_contracts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_work_time_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_work_time_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_work_time_partner`
    FOREIGN KEY (`partner_id`) REFERENCES `c_mod_partners_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_work_time_project`
    FOREIGN KEY (`project_id`) REFERENCES `c_mod_projects_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_work_time_stage`
    FOREIGN KEY (`stage_id`) REFERENCES `c_mod_project_stages_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_work_time_task`
    FOREIGN KEY (`task_id`) REFERENCES `c_mod_project_tasks_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_work_time_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `c_mod_tickets_records` (`id`) ON DELETE SET NULL,
  KEY `idx_c_mod_work_time_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_work_time_records_co_owners
CREATE TABLE IF NOT EXISTS `c_mod_work_time_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_wt_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_wt_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_wt_co_user` (`user_id`,`record_id`),
  KEY `idx_wt_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_wt_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_work_time_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_work_time_records_relations
CREATE TABLE IF NOT EXISTS `c_mod_work_time_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_c_wt_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_c_wt_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_c_wt_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_work_time_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views
