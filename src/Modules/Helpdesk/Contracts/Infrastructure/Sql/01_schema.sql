-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Contracts - Schema
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_contracts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `contract_no` varchar(64) NOT NULL,
  `contract_name` varchar(255) NOT NULL,
  `contract_type` varchar(64) NOT NULL DEFAULT 'sla_support',
  `contract_status` varchar(32) NOT NULL DEFAULT 'active',
  `company_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `signed_date` date DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `notice_period_days` int(11) DEFAULT 30,
  `auto_renewal` tinyint(1) NOT NULL DEFAULT 0,
  `sla_level` varchar(32) NOT NULL DEFAULT 'silver',
  `support_hours` varchar(32) NOT NULL DEFAULT 'business_8_16',
  `response_time_p1` int(11) DEFAULT NULL COMMENT 'Response time for P1 critical in minutes',
  `resolution_time_p1` int(11) DEFAULT NULL COMMENT 'Resolution time for P1 critical in hours',
  `response_time_std` int(11) DEFAULT NULL COMMENT 'Response time for standard tickets in hours',
  `resolution_time_std` int(11) DEFAULT NULL COMMENT 'Resolution time for standard tickets in hours',
  `included_hours` decimal(8,2) NOT NULL DEFAULT 0.00,
  `used_hours_current_cycle` decimal(8,2) NOT NULL DEFAULT 0.00,
  `remaining_hours_current_cycle` decimal(8,2) NOT NULL DEFAULT 0.00,
  `overtime_hours_current_cycle` decimal(8,2) NOT NULL DEFAULT 0.00,
  `hourly_rate_overtime` decimal(15,2) DEFAULT NULL,
  `hours_rollover` tinyint(1) NOT NULL DEFAULT 0,
  `holiday_calendar_code` varchar(16) NOT NULL DEFAULT 'PL',
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `contract_value_net` decimal(15,2) DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT 'PLN',
  `billing_frequency` varchar(32) NOT NULL DEFAULT 'monthly',
  `payment_terms_days` int(11) DEFAULT 14,
  `scope_of_work` text DEFAULT NULL,
  `exclusions` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_contract_no` (`contract_no`),
  KEY `idx_h_contracts_company` (`company_id`),
  KEY `idx_h_contracts_contact` (`contact_id`),
  KEY `idx_h_contracts_parent` (`parent_id`),
  KEY `idx_h_contracts_status` (`contract_status`),
  KEY `idx_h_contracts_sla` (`sla_level`),
  KEY `idx_h_contracts_dates` (`start_date`,`end_date`),
  KEY `idx_h_contracts_owner` (`owner`),
  KEY `idx_h_contracts_pinned` (`is_pinned`,`id`),
  KEY `idx_h_contracts_special_access` (`special_access`),
  CONSTRAINT `fk_h_contracts_company`
    FOREIGN KEY (`company_id`) REFERENCES `h_mod_companies_records` (`id`) ON DELETE CASCADE,
  KEY `idx_h_mod_contracts_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_contracts_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_ctr_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_h_ctr_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_h_ctr_co_user` (`user_id`),
  KEY `idx_h_ctr_co_structure` (`structure_id`),
  CONSTRAINT `fk_h_ctr_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `h_mod_contracts_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
