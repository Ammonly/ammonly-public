-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Tickets - Schema (Part 1)
-- ============================================================================

-- Table: t2_mod_tickets_records
CREATE TABLE IF NOT EXISTS `t2_mod_tickets_records` (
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
  `csat_rating` tinyint(3) unsigned DEFAULT NULL COMMENT 'Customer satisfaction score 1-5',
  `csat_comment` text DEFAULT NULL,
  `csat_token` varchar(128) DEFAULT NULL,
  `csat_token_issued_at` datetime DEFAULT NULL,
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
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1=Synchronize across tiers, 0=Internal Workspace only',
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '1=Shared across tiers, 0=Internal CRM only',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ticket_no` (`ticket_no`),
  KEY `idx_tickets_company_id` (`company_id`),
  KEY `idx_tickets_contract_id` (`contract_id`),
  KEY `idx_tickets_status` (`ticket_status`),
  KEY `idx_tickets_priority` (`priority`),
  KEY `idx_tickets_category` (`category`),
  KEY `idx_tickets_owner` (`owner`),
  KEY `idx_tickets_parent` (`parent_id`),
  KEY `idx_tickets_pinned` (`is_pinned`,`id`),
  KEY `idx_tickets_resolution_due` (`resolution_due`),
  KEY `idx_tickets_csat_token` (`csat_token`, `special_access`),
  KEY `idx_tickets_pending_sweep` (`special_access`, `ticket_status`, `pending_until`),
  KEY `idx_tickets_sla_sweep` (`special_access`, `ticket_status`, `resolution_due`),
  KEY `fk_tickets_created_by` (`created_by`),
  CONSTRAINT `fk_tickets_contract`
    FOREIGN KEY (`contract_id`) REFERENCES `t2_mod_contracts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_tickets_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_tickets_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_tickets_parent` FOREIGN KEY (`parent_id`) REFERENCES `t2_mod_tickets_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_rel_tickets_contacts_records
CREATE TABLE IF NOT EXISTS `t2_rel_tickets_contacts_records` (
  `ticket_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  `role` varchar(64) NOT NULL DEFAULT 'requester',
  PRIMARY KEY (`ticket_id`,`contact_id`),
  KEY `idx_rel_contact_id` (`contact_id`),
  CONSTRAINT `fk_rel_tc_ticket` FOREIGN KEY (`ticket_id`) REFERENCES `t2_mod_tickets_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_mod_tickets_records_co_owners
CREATE TABLE IF NOT EXISTS `t2_mod_tickets_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tck_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_tck_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_tck_co_user` (`user_id`,`record_id`),
  KEY `idx_tck_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_tck_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_tickets_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Drop legacy compatibility views

-- ============================================================================
-- Relational Tag Assignments: t2_mod_tickets_tags (record_id <-> tag_id)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t2_mod_tickets_tags` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id`  INT UNSIGNED NOT NULL COMMENT 'FK to mod_tickets_records.id',
    `tag_id`     INT UNSIGNED NOT NULL COMMENT 'FK to core_tag_value_records.id',
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_tickets_tags_record_tag` (`record_id`, `tag_id`),
    KEY `idx_tickets_tags_tag_record`       (`tag_id`, `record_id`),
    KEY `idx_tickets_tags_record_id`        (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
