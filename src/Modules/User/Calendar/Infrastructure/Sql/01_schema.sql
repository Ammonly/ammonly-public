-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Calendar - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_calendar_records
CREATE TABLE IF NOT EXISTS `c_mod_calendar_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `c_uid` varchar(255) DEFAULT NULL COMMENT 'CalDAV UID (RFC 5545)',
  `c_etag` varchar(64) DEFAULT NULL COMMENT 'CalDAV ETag version',
  `sequence` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'iCalendar revision sequence',
  `subject` varchar(255) NOT NULL,
  `start_date` datetime NOT NULL,
  `end_date` datetime NOT NULL,
  `is_all_day` tinyint(1) NOT NULL DEFAULT 0,
  `location` varchar(255) DEFAULT NULL,
  `meeting_url` varchar(255) DEFAULT NULL,
  `event_type` varchar(32) NOT NULL DEFAULT 'meeting',
  `status` varchar(32) NOT NULL DEFAULT 'planned',
  `c_isopaque` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=Opaque (Busy), 0=Transparent (Free)',
  `color` varchar(32) NOT NULL DEFAULT 'primary',
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'Parent event ID (1:M)',
  `company_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `organizations` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: companies, partners',
  `related_party_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic party: companies, partners, suppliers',
  `contact_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic contact: contacts',
  `partner_id` int(10) unsigned DEFAULT NULL,
  `process_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: contracts, projects',
  `project_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `subprocess_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: tickets, project_tasks',
  `task_id` int(10) unsigned DEFAULT NULL,
  `stage_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `priority` varchar(32) NOT NULL DEFAULT 'normal',
  `description` text DEFAULT NULL,
  `reminder_minutes` int(11) DEFAULT 15,
  `reminders` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`reminders`)),
  `attendees` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`attendees`)),
  `recurrence_rule` varchar(255) DEFAULT NULL,
  `recurrence_exceptions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`recurrence_exceptions`)),
  `recurrence_parent_id` int(10) unsigned DEFAULT NULL,
  `recurrence_id` datetime DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_calendar_c_uid` (`c_uid`),
  KEY `idx_calendar_dates` (`start_date`,`end_date`),
  KEY `idx_calendar_owner_dates` (`owner`,`start_date`),
  KEY `idx_calendar_owner_end_date` (`owner`,`end_date`),
  KEY `idx_calendar_status` (`status`),
  KEY `idx_calendar_parent_id` (`parent_id`),
  KEY `idx_calendar_company` (`company_id`),
  KEY `idx_calendar_contact` (`contact_id`),
  KEY `idx_calendar_organizations` (`organizations`),
  KEY `idx_calendar_related_party` (`related_party_ref`),
  KEY `idx_calendar_partner` (`partner_id`),
  KEY `idx_calendar_process` (`process_ref`),
  KEY `idx_calendar_project` (`project_id`),
  KEY `idx_calendar_contract` (`contract_id`),
  KEY `idx_calendar_subprocess` (`subprocess_ref`),
  KEY `idx_calendar_task` (`task_id`),
  KEY `idx_calendar_stage` (`stage_id`),
  KEY `idx_calendar_ticket` (`ticket_id`),
  KEY `idx_calendar_owner` (`owner`),
  KEY `idx_calendar_created_by` (`created_by`),
  KEY `idx_calendar_created_at` (`created_at`),
  KEY `idx_calendar_status_owner_start` (`special_access`,`owner`,`status`,`start_date`),
  KEY `idx_calendar_status_owner_end` (`special_access`,`owner`,`status`,`end_date`),
  KEY `idx_calendar_status_supervisor` (`special_access`,`status`,`end_date`,`start_date`),
  KEY `idx_calendar_recurrence_parent` (`recurrence_parent_id`),
  KEY `idx_calendar_access_end_start` (`special_access`,`end_date`,`start_date`),
  CONSTRAINT `fk_calendar_company`
    FOREIGN KEY (`company_id`) REFERENCES `c_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calendar_contact`
    FOREIGN KEY (`contact_id`) REFERENCES `c_mod_contacts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calendar_contract`
    FOREIGN KEY (`contract_id`) REFERENCES `c_mod_contracts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calendar_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_calendar_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_calendar_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `c_mod_calendar_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calendar_partner`
    FOREIGN KEY (`partner_id`) REFERENCES `c_mod_partners_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calendar_project`
    FOREIGN KEY (`project_id`) REFERENCES `c_mod_projects_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calendar_recurrence_parent`
    FOREIGN KEY (`recurrence_parent_id`) REFERENCES `c_mod_calendar_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_calendar_stage`
    FOREIGN KEY (`stage_id`) REFERENCES `c_mod_project_stages_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calendar_task`
    FOREIGN KEY (`task_id`) REFERENCES `c_mod_project_tasks_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_calendar_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `c_mod_tickets_records` (`id`) ON DELETE SET NULL,
  KEY `idx_c_mod_calendar_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_calendar_records_relations
CREATE TABLE IF NOT EXISTS `c_mod_calendar_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_c_cal_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_c_cal_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_c_cal_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_calendar_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views
