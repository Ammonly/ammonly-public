-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Helpdesk/WorkTime - Schema Definition (h_mod_work_time_records)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_work_time_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `work_time_no` varchar(64) DEFAULT NULL,
  `ticket_id` int(10) unsigned NOT NULL COMMENT 'FK to h_mod_tickets_records',
  `company_id` int(10) unsigned NOT NULL COMMENT 'FK to h_mod_companies_records (Tenant isolation)',
  `contract_id` int(10) unsigned DEFAULT NULL,
  `subject` varchar(255) NOT NULL COMMENT 'Work time entry subject / task description',
  `work_time_type` varchar(32) NOT NULL DEFAULT 'work' COMMENT 'work, consultation, analysis, development',
  `billing_status` varchar(32) NOT NULL DEFAULT 'unbilled',
  `start_date` datetime NOT NULL COMMENT 'Task execution start datetime',
  `end_date` datetime NOT NULL COMMENT 'Task execution end datetime',
  `duration_hours` decimal(8,2) NOT NULL DEFAULT 0.00 COMMENT 'Duration in hours',
  `duration_minutes` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Duration in minutes',
  `rate_multiplier` decimal(5,2) NOT NULL DEFAULT 1.00,
  `currency` varchar(16) NOT NULL DEFAULT 'PLN',
  `is_billable` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Flag indicating if work is billable',
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `hourly_rate` decimal(15,2) DEFAULT NULL COMMENT 'Hourly rate (controlled by sync profile / field permissions)',
  `total_amount` decimal(15,2) DEFAULT NULL COMMENT 'Total amount (controlled by sync profile / field permissions)',
  `description` text DEFAULT NULL COMMENT 'Detailed technical notes of work performed',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'Creator ID',
  `owner` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'Assigned engineer (resolved via p_core_sync_actors)',
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_hd_wt_ticket` (`ticket_id`),
  KEY `idx_hd_wt_company` (`company_id`),
  KEY `idx_hd_wt_dates` (`start_date`, `end_date`),
  KEY `idx_hd_wt_owner` (`owner`),
  KEY `idx_hd_wt_special_access` (`special_access`),
  CONSTRAINT `fk_hd_wt_ticket` FOREIGN KEY (`ticket_id`)
    REFERENCES `h_mod_tickets_records` (`id`) ON DELETE CASCADE,
  KEY `idx_h_mod_work_time_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
