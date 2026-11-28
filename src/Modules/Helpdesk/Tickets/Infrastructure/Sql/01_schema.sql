-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Tickets - Schema
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_tickets_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ticket_no` varchar(64) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `ticket_type` varchar(64) NOT NULL DEFAULT 'incident',
  `ticket_status` varchar(32) NOT NULL DEFAULT 'verification',
  `category` varchar(32) NOT NULL DEFAULT 'software',
  `tags` text DEFAULT NULL COMMENT 'JSON array of assigned user tags',
  `priority` varchar(32) NOT NULL DEFAULT 'p3_medium',
  `urgency` varchar(32) DEFAULT 'medium',
  `impact` varchar(32) DEFAULT 'user',
  `company_id` int(10) unsigned NOT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `sold_item_id` int(10) unsigned DEFAULT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `channel` varchar(32) NOT NULL DEFAULT 'portal',
  `first_response_due` datetime DEFAULT NULL,
  `first_response_at` datetime DEFAULT NULL,
  `resolution_due` datetime DEFAULT NULL COMMENT 'SLA target resolution deadline',
  `resolved_at` datetime DEFAULT NULL COMMENT 'Actual resolution timestamp',
  `sla_status` varchar(32) NOT NULL DEFAULT 'within_sla',
  `estimated_hours` decimal(8,2) NOT NULL DEFAULT 0.00,
  `spent_hours` decimal(8,2) NOT NULL DEFAULT 0.00,
  `is_billable` tinyint(1) NOT NULL DEFAULT 0,
  `resolution_code` varchar(64) DEFAULT NULL,
  `resolution_comment` text DEFAULT NULL,
  `csat_rating` tinyint(3) unsigned DEFAULT NULL COMMENT 'Satisfaction score 1-5',
  `csat_comment` text DEFAULT NULL,
  `csat_token` varchar(128) DEFAULT NULL,
  `csat_submitted_at` datetime DEFAULT NULL,
  `is_locked` tinyint(1) NOT NULL DEFAULT 0,
  `locked_by` int(10) unsigned DEFAULT NULL,
  `locked_at` datetime DEFAULT NULL,
  `pending_until` datetime DEFAULT NULL,
  `pending_auto_action` varchar(32) DEFAULT NULL,
  `pending_notified_at` datetime DEFAULT NULL,
  `sla_is_paused` tinyint(1) NOT NULL DEFAULT 0,
  `sla_paused_at` datetime DEFAULT NULL,
  `sla_paused_total_seconds` int(10) unsigned NOT NULL DEFAULT 0,
  `description` text DEFAULT NULL,
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=Synchronize with CRM, 0=Helpdesk only',
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 1 COMMENT '1=Shared with CRM, 0=Helpdesk only',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_ticket_no` (`ticket_no`),
  KEY `idx_h_tickets_company_id` (`company_id`),
  KEY `idx_h_tickets_contract_id` (`contract_id`),
  KEY `idx_h_tickets_status` (`ticket_status`),
  KEY `idx_h_tickets_priority` (`priority`),
  KEY `idx_h_tickets_category` (`category`),
  KEY `idx_h_tickets_owner` (`owner`),
  KEY `idx_h_tickets_parent` (`parent_id`),
  KEY `idx_h_tickets_pinned` (`is_pinned`,`id`),
  KEY `idx_h_tickets_resolution_due` (`resolution_due`),
  KEY `idx_h_tickets_special_access` (`special_access`),
  CONSTRAINT `fk_h_tickets_company`
    FOREIGN KEY (`company_id`) REFERENCES `h_mod_companies_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_h_tickets_contract`
    FOREIGN KEY (`contract_id`) REFERENCES `h_mod_contracts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_h_tickets_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `h_mod_tickets_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_tickets_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_tck_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_h_tck_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_h_tck_co_user` (`user_id`),
  KEY `idx_h_tck_co_structure` (`structure_id`),
  CONSTRAINT `fk_h_tck_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `h_mod_tickets_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_rel_tickets_contacts_records` (
  `ticket_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  `role` varchar(64) NOT NULL DEFAULT 'requester',
  PRIMARY KEY (`ticket_id`,`contact_id`),
  KEY `idx_h_rel_tc_contact` (`contact_id`),
  CONSTRAINT `fk_h_rel_tc_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `h_mod_tickets_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
