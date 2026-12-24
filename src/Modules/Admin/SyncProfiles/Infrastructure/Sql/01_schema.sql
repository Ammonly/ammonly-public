-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/SyncProfiles - Core Synchronization Engine Schema
-- ============================================================================

-- Table: p_mod_sync_profiles_records
CREATE TABLE IF NOT EXISTS `p_mod_sync_profiles_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL COMMENT 'Sync profile display title',
  `source_tier` varchar(32) NOT NULL DEFAULT 'crm' COMMENT 'Primary source tier (crm, helpdesk, panel, shop)',
  `target_tier` varchar(32) NOT NULL DEFAULT 'helpdesk' COMMENT 'Primary target tier (helpdesk, crm, panel, shop)',
  `direction` varchar(32) NOT NULL DEFAULT 'bidirectional'
    COMMENT 'crm_to_helpdesk, helpdesk_to_crm, bidirectional',
  `conflict_resolution` varchar(32) NOT NULL DEFAULT 'crm_wins'
    COMMENT 'crm_wins, helpdesk_wins, last_write_wins',
  `is_active` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Active sync schedule status',
  `sync_interval_minutes` int(10) unsigned NOT NULL DEFAULT 15 COMMENT 'Sync interval in minutes',
  `residency_mode` varchar(24) NOT NULL DEFAULT 'persistent'
    COMMENT 'Target tier data residency: persistent or on_demand',
  `hydration_circuit_breaker_per_min` int(10) unsigned NOT NULL DEFAULT 30
    COMMENT 'Max distinct on-demand principal hydrations per minute',
  `description` text DEFAULT NULL COMMENT 'Sync profile description and operational notes',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_sync_prof_active` (`is_active`),
  KEY `idx_sync_prof_direction` (`direction`),
  KEY `idx_sync_prof_owner` (`owner`),
  KEY `idx_p_mod_sync_profiles_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_core_sync_profile_modules
CREATE TABLE IF NOT EXISTS `p_core_sync_profile_modules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `profile_id` int(10) unsigned NOT NULL,
  `source_tier` varchar(32) NOT NULL DEFAULT 'crm',
  `target_tier` varchar(32) NOT NULL DEFAULT 'helpdesk',
  `source_module` varchar(64) NOT NULL COMMENT 'Source module name (e.g. tickets, companies, documents)',
  `target_module` varchar(64) NOT NULL COMMENT 'Target module name (e.g. tickets, companies, documents)',
  `direction` varchar(32) NOT NULL DEFAULT 'bidirectional'
    COMMENT 'crm_to_helpdesk, helpdesk_to_crm, bidirectional',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sync_sub_entities` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Synchronize sub-entities (comments, documents, emails)',
  `filter_criteria` text DEFAULT NULL COMMENT 'JSON filter criteria e.g. exclude internal comments',
  `ownership_policy_json` text DEFAULT NULL COMMENT 'JSON ownership & contact-to-co_owners translation rules',
  `special_mechanisms_json` text DEFAULT NULL COMMENT 'JSON active special conversion mechanisms (Step 3)',
  `sync_scope_mode` varchar(32) NOT NULL DEFAULT 'all_historical'
    COMMENT 'new_only, from_date, from_record_id, all_historical',
  `sync_from_date` datetime DEFAULT NULL COMMENT 'Watermark start date for historical sync',
  `sync_from_record_id` int(10) unsigned DEFAULT NULL COMMENT 'Watermark minimum record ID',
  `last_cursor_id` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Last scanned record ID cursor',
  `last_scan_at` datetime(6) DEFAULT NULL COMMENT 'Last delta scan timestamp',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_spm_profile` (`profile_id`),
  KEY `idx_spm_modules` (`source_module`, `target_module`),
  CONSTRAINT `fk_spm_profile` FOREIGN KEY (`profile_id`)
    REFERENCES `p_mod_sync_profiles_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_core_sync_profile_fields
CREATE TABLE IF NOT EXISTS `p_core_sync_profile_fields` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `profile_module_id` int(10) unsigned NOT NULL,
  `source_field` varchar(64) NOT NULL COMMENT 'Source field key',
  `target_field` varchar(64) NOT NULL COMMENT 'Target field key',
  `field_direction` varchar(32) NOT NULL DEFAULT 'bidirectional'
    COMMENT 'bidirectional, source_to_target, target_to_source',
  `is_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `transformation_type` varchar(32) NOT NULL DEFAULT 'direct'
    COMMENT 'direct, static, picklist_map, expression',
  `transformation_rule` text DEFAULT NULL COMMENT 'JSON value dictionary or mapping config',
  `is_bidirectional` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sync_profile_field` (`profile_module_id`, `source_field`, `target_field`),
  KEY `idx_spf_module` (`profile_module_id`),
  CONSTRAINT `fk_spf_module` FOREIGN KEY (`profile_module_id`)
    REFERENCES `p_core_sync_profile_modules` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_core_sync_identity_map (Full Per-Module & Per-Record Cross-Tier Correlation Registry)
CREATE TABLE IF NOT EXISTS `p_core_sync_identity_map` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `profile_id` int(10) unsigned DEFAULT NULL,
  `source_tier` varchar(32) NOT NULL COMMENT 'crm, helpdesk, panel, shop',
  `source_module_id` int(10) unsigned DEFAULT NULL COMMENT 'Source module ID (e.g. 50 for CRM tickets)',
  `source_module` varchar(64) NOT NULL,
  `source_table` varchar(64) DEFAULT NULL COMMENT 'Physical source table e.g. c_mod_tickets_records',
  `source_record_id` int(10) unsigned NOT NULL,
  `target_tier` varchar(32) NOT NULL COMMENT 'helpdesk, crm, panel, shop',
  `target_module_id` int(10) unsigned DEFAULT NULL COMMENT 'Target module ID (e.g. 2050 for Helpdesk tickets)',
  `target_module` varchar(64) NOT NULL,
  `target_table` varchar(64) DEFAULT NULL COMMENT 'Physical target table e.g. h_mod_tickets_records',
  `target_record_id` int(10) unsigned NOT NULL,
  `parent_module` varchar(64) DEFAULT NULL COMMENT 'Parent module for sub-entities (e.g. tickets)',
  `source_parent_record_id` int(10) unsigned DEFAULT NULL COMMENT 'Parent record ID in source tier',
  `target_parent_record_id` int(10) unsigned DEFAULT NULL COMMENT 'Parent record ID in target tier',
  `last_sync_direction` varchar(32) NOT NULL DEFAULT 'crm_to_helpdesk',
  `sync_count` int(10) unsigned NOT NULL DEFAULT 1,
  `last_synced_fields` longtext DEFAULT NULL,
  `first_synced_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `last_synced_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `source_version_hash` varchar(64) DEFAULT NULL,
  `target_version_hash` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sync_map_pair`
    (`source_tier`, `source_module`, `source_record_id`, `target_tier`, `target_module`),
  KEY `idx_sync_map_target` (`target_tier`, `target_module`, `target_record_id`),
  KEY `idx_sync_map_parent_src` (`parent_module`, `source_parent_record_id`),
  KEY `idx_sync_map_parent_tgt` (`parent_module`, `target_parent_record_id`),
  KEY `idx_sync_map_profile` (`profile_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_core_sync_queue_records
CREATE TABLE IF NOT EXISTS `p_core_sync_queue_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `profile_id` int(10) unsigned DEFAULT NULL,
  `trace_id` varchar(64) NOT NULL,
  `source_tier` varchar(32) NOT NULL,
  `target_tier` varchar(32) NOT NULL,
  `module_name` varchar(64) NOT NULL,
  `source_record_id` int(10) unsigned NOT NULL,
  `target_record_id` int(10) unsigned DEFAULT NULL,
  `operation` varchar(16) NOT NULL COMMENT 'create, update, delete',
  `status` varchar(32) NOT NULL DEFAULT 'pending'
    COMMENT 'pending, processing, completed, failed, skipped',
  `payload_hash` varchar(64) DEFAULT NULL COMMENT 'SHA-256 checksum of source record state',
  `changed_fields_json` text DEFAULT NULL COMMENT 'JSON list of modified fields or delta snapshot',
  `worker_lock_token` varchar(64) DEFAULT NULL COMMENT 'Transactional worker claim lock token',
  `locked_at` datetime(6) DEFAULT NULL COMMENT 'Timestamp when worker claimed the job',
  `retry_count` int(10) unsigned NOT NULL DEFAULT 0,
  `max_retries` int(10) unsigned NOT NULL DEFAULT 5,
  `error_message` text DEFAULT NULL,
  `scheduled_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `processed_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_sync_queue_status_sched` (`status`, `scheduled_at`),
  KEY `idx_sync_queue_trace` (`trace_id`),
  KEY `idx_sync_queue_module_rec` (`module_name`, `source_record_id`),
  KEY `idx_sync_queue_dedup` (`profile_id`, `source_tier`, `module_name`, `source_record_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_mod_sync_monitor_records
CREATE TABLE IF NOT EXISTS `p_mod_sync_monitor_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `queue_id` bigint(20) unsigned DEFAULT NULL,
  `trace_id` varchar(64) NOT NULL,
  `profile_id` int(10) unsigned DEFAULT NULL,
  `direction` varchar(32) NOT NULL COMMENT 'crm_to_helpdesk, helpdesk_to_crm',
  `source_tier` varchar(32) NOT NULL,
  `target_tier` varchar(32) NOT NULL,
  `module_name` varchar(64) NOT NULL,
  `source_record_id` int(10) unsigned NOT NULL,
  `target_record_id` int(10) unsigned DEFAULT NULL,
  `http_method` varchar(10) NOT NULL COMMENT 'GET, POST, PUT, DELETE',
  `endpoint_url` varchar(255) NOT NULL,
  `http_status` int(5) unsigned DEFAULT NULL COMMENT '200, 201, 400, 422, 500',
  `duration_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `request_payload` longtext DEFAULT NULL CHECK (json_valid(`request_payload`)),
  `response_payload` longtext DEFAULT NULL CHECK (json_valid(`response_payload`)),
  `diff_summary` longtext DEFAULT NULL CHECK (json_valid(`diff_summary`)),
  `status` varchar(32) NOT NULL COMMENT 'success, failed, skipped',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_sync_audit_trace` (`trace_id`),
  KEY `idx_sync_audit_status_created` (`status`, `created_at`),
  KEY `idx_sync_audit_module_rec` (`module_name`, `source_record_id`),
  KEY `idx_sync_audit_profile` (`profile_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: h_mod_emails_records (Synchronized Ticket Email Correspondence in Helpdesk Portal)
CREATE TABLE IF NOT EXISTS `h_mod_emails_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_email_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `partner_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `related_party_ref` varchar(64) DEFAULT NULL,
  `contact_ref` varchar(64) DEFAULT NULL,
  `process_ref` varchar(64) DEFAULT NULL,
  `subprocess_ref` varchar(64) DEFAULT NULL,
  `direction` varchar(16) NOT NULL DEFAULT 'inbound',
  `from_name` varchar(128) DEFAULT NULL,
  `from_email` varchar(128) NOT NULL DEFAULT '',
  `to_email` varchar(255) NOT NULL DEFAULT '',
  `reply_to` varchar(128) DEFAULT NULL,
  `to_emails` text DEFAULT NULL,
  `cc_emails` text DEFAULT NULL,
  `subject` varchar(255) NOT NULL DEFAULT '',
  `body_html` longtext DEFAULT NULL,
  `body_text` longtext DEFAULT NULL,
  `mailbox_id` int(10) unsigned NOT NULL DEFAULT 0,
  `email_status` varchar(32) NOT NULL DEFAULT 'received',
  `received_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `has_attachments` tinyint(1) NOT NULL DEFAULT 0,
  `sent_at` datetime DEFAULT NULL,
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=Synchronize with CRM, 0=Local only',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_h_emails_ticket` (`ticket_id`),
  KEY `idx_h_emails_crm_id` (`crm_email_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_emails_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_h_eml_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_h_eml_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_h_eml_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `h_mod_emails_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed Baseline Profile 1: Default CRM <-> Helpdesk Sync
INSERT INTO `p_mod_sync_profiles_records`
  (`id`, `name`, `source_tier`, `target_tier`, `direction`, `conflict_resolution`, `is_active`,
   `sync_interval_minutes`, `description`, `special_access`, `created_by`, `owner`)
VALUES
  (1, 'Default Synchronization CRM ⮂ Helpdesk', 'crm', 'helpdesk', 'bidirectional', 'crm_wins', 1, 15,
   'Automatic synchronization of tickets, comments, documents, emails, and sold items between CRM and Helpdesk',
   1, 1, 1)
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `direction` = VALUES(`direction`),
  `conflict_resolution` = VALUES(`conflict_resolution`);

-- Table: p_core_sync_actors
CREATE TABLE IF NOT EXISTS `p_core_sync_actors` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `actor_key` varchar(128) NOT NULL COMMENT 'Format: {tier}:{entity_type}:{id}, e.g. crm:user:15',
  `tier` varchar(32) NOT NULL COMMENT 'crm, helpdesk, panel',
  `entity_type` varchar(32) NOT NULL COMMENT 'user, contact, helpdesk_user',
  `entity_id` int(10) unsigned NOT NULL,
  `first_name` varchar(128) DEFAULT NULL,
  `last_name` varchar(128) DEFAULT NULL,
  `full_name` varchar(255) NOT NULL,
  `email` varchar(128) DEFAULT NULL,
  `avatar_url` varchar(255) DEFAULT NULL,
  `related_contact_id` int(10) unsigned DEFAULT NULL,
  `related_company_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sync_actor_key` (`actor_key`),
  KEY `idx_sync_actor_entity` (`tier`, `entity_type`, `entity_id`),
  KEY `idx_sync_actor_contact` (`related_contact_id`),
  KEY `idx_sync_actor_company` (`related_company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical Per-Tier Tables for Actors, Identity Map, Profiles, and Monitor
CREATE TABLE IF NOT EXISTS `h_core_sync_actors` LIKE `p_core_sync_actors`;
CREATE TABLE IF NOT EXISTS `c_core_sync_actors` LIKE `p_core_sync_actors`;
CREATE TABLE IF NOT EXISTS `s_core_sync_actors` LIKE `p_core_sync_actors`;

CREATE TABLE IF NOT EXISTS `h_core_sync_identity_map` LIKE `p_core_sync_identity_map`;
CREATE TABLE IF NOT EXISTS `c_core_sync_identity_map` LIKE `p_core_sync_identity_map`;
CREATE TABLE IF NOT EXISTS `s_core_sync_identity_map` LIKE `p_core_sync_identity_map`;

CREATE TABLE IF NOT EXISTS `h_mod_sync_profiles_records` LIKE `p_mod_sync_profiles_records`;
CREATE TABLE IF NOT EXISTS `c_mod_sync_profiles_records` LIKE `p_mod_sync_profiles_records`;
CREATE TABLE IF NOT EXISTS `s_mod_sync_profiles_records` LIKE `p_mod_sync_profiles_records`;

CREATE TABLE IF NOT EXISTS `h_mod_sync_monitor_records` LIKE `p_mod_sync_monitor_records`;
CREATE TABLE IF NOT EXISTS `c_mod_sync_monitor_records` LIKE `p_mod_sync_monitor_records`;
CREATE TABLE IF NOT EXISTS `s_mod_sync_monitor_records` LIKE `p_mod_sync_monitor_records`;

-- Seed Default Modules for Profile 1
INSERT INTO `p_core_sync_profile_modules`
  (`id`, `profile_id`, `source_tier`, `target_tier`, `source_module`, `target_module`, `direction`, `is_active`,
   `sync_sub_entities`, `filter_criteria`, `ownership_policy_json`)
VALUES
  (1, 1, 'crm', 'helpdesk', 'tickets', 'tickets', 'bidirectional', 1, 1,
   '{"require_sync_flag": true, "exclude_internal_comments": true}',
   CONCAT(
       '{"source_to_target":{"shared_with":{"enabled":true,"sources":["related_contacts_all",',
       '"source_owner_user"]},"owner":{"strategy_chain":["match_target_user_by_email",',
       '"fixed_target_user"],"auto_provision_virtual":true},"co_owners":{"strategy":"none"}},',
       '"target_to_source":{"shared_with":{"enabled":true,"sources":["source_owner_user",',
       '"passthrough_shared_with"]},"owner":{"strategy_chain":["inherit_related_entity_owner",',
       '"fixed_target_user"],"entity_priority":["company","contact"]},',
       '"co_owners":{"strategy":"inherit_related_entity_co_owners"}}}'
   )),
  (2, 1, 'crm', 'helpdesk', 'comments', 'comments', 'bidirectional', 1, 0,
   '{"require_sync_flag": true, "is_internal": false}', NULL),
  (3, 1, 'crm', 'helpdesk', 'documents', 'documents', 'bidirectional', 1, 0,
   '{"require_sync_flag": true}', NULL),
  (4, 1, 'crm', 'helpdesk', 'companies', 'companies', 'crm_to_helpdesk', 1, 0,
   '{"is_helpdesk_enabled": 1}', NULL),
  (5, 1, 'crm', 'helpdesk', 'work_time', 'work_time', 'crm_to_helpdesk', 1, 0, NULL, NULL),
  (6, 1, 'crm', 'helpdesk', 'emails', 'emails', 'bidirectional', 1, 0,
   '{"require_sync_flag": true}', NULL),
  (7, 1, 'crm', 'helpdesk', 'sold_items', 'sold_items', 'crm_to_helpdesk', 1, 0, NULL, NULL),
  (8, 1, 'crm', 'helpdesk', 'knowledge_base', 'knowledge_base', 'crm_to_helpdesk', 1, 0, NULL, NULL)
ON DUPLICATE KEY UPDATE
  `source_module` = VALUES(`source_module`),
  `target_module` = VALUES(`target_module`),
  `ownership_policy_json` = VALUES(`ownership_policy_json`);

-- Seed Default Field Mappings for Profile 1 Modules
INSERT INTO `p_core_sync_profile_fields`
  (`id`, `profile_module_id`, `source_field`, `target_field`, `transformation_type`,
   `transformation_rule`, `is_bidirectional`)
VALUES
  (1, 1, 'ticket_no', 'ticket_no', 'direct', NULL, 1),
  (2, 1, 'subject', 'subject', 'direct', NULL, 1),
  (3, 1, 'description', 'description', 'direct', NULL, 1),
  (4, 1, 'ticket_status', 'ticket_status', 'picklist_map',
   '{"new":"open","in_progress":"in_progress","resolved":"closed"}', 1),
  (5, 1, 'priority', 'priority', 'picklist_map',
   '{"low":"low","medium":"normal","high":"urgent"}', 1),
  (6, 1, 'category', 'category', 'direct', NULL, 1),
  (7, 1, 'urgency', 'urgency', 'direct', NULL, 1),
  (8, 1, 'channel', 'channel', 'direct', NULL, 1),
  (9, 1, 'first_response_due', 'first_response_due', 'direct', NULL, 1),
  (10, 1, 'resolution_due', 'resolution_due', 'direct', NULL, 1),
  (11, 1, 'resolved_at', 'resolved_at', 'direct', NULL, 1),
  (12, 1, 'estimated_hours', 'estimated_hours', 'direct', NULL, 1),
  (13, 1, 'spent_hours', 'spent_hours', 'direct', NULL, 1),
  (14, 1, 'csat_rating', 'csat_rating', 'direct', NULL, 1),
  (15, 4, 'name', 'name', 'direct', NULL, 1),
  (16, 4, 'email', 'email', 'direct', NULL, 1),
  (17, 4, 'phone', 'phone', 'direct', NULL, 1),
  (18, 4, 'website', 'website', 'direct', NULL, 1),
  (19, 4, 'tax_identifier', 'tax_identifier', 'direct', NULL, 1),
  (20, 4, 'description', 'description', 'direct', NULL, 1),
  (21, 4, 'is_active', 'is_active', 'direct', NULL, 1),
  (22, 2, 'content', 'content', 'direct', NULL, 1),
  (23, 2, 'is_pinned', 'is_pinned', 'direct', NULL, 1),
  (24, 2, 'is_verified', 'is_verified', 'direct', NULL, 1),
  (25, 2, 'created_at', 'created_at', 'direct', NULL, 1),
  (26, 3, 'document_name', 'document_name', 'direct', NULL, 1),
  (27, 3, 'document_type', 'document_type', 'direct', NULL, 1),
  (28, 3, 'document_status', 'document_status', 'direct', NULL, 1),
  (29, 3, 'description', 'description', 'direct', NULL, 1),
  (30, 3, 'current_version', 'current_version', 'direct', NULL, 1),
  (31, 3, 'expiry_date', 'expiry_date', 'direct', NULL, 1),
  (32, 3, 'is_active', 'is_active', 'direct', NULL, 1)
ON DUPLICATE KEY UPDATE
  `source_field` = VALUES(`source_field`),
  `target_field` = VALUES(`target_field`);
