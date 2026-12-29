-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/SyncProfiles - Core Synchronization Engine Schema
-- ============================================================================

-- Table: t1_mod_sync_profiles_records
CREATE TABLE IF NOT EXISTS `t1_mod_sync_profiles_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL COMMENT 'Sync profile display title',
  `source_tier` varchar(32) NOT NULL DEFAULT 'workspace' COMMENT 'Primary source tier (workspace, cms, panel)',
  `target_tier` varchar(32) NOT NULL DEFAULT 'cms' COMMENT 'Primary target tier (cms, workspace, panel)',
  `direction` varchar(32) NOT NULL DEFAULT 'bidirectional'
    COMMENT 'workspace_to_cms, cms_to_workspace, bidirectional',
  `conflict_resolution` varchar(32) NOT NULL DEFAULT 'workspace_wins'
    COMMENT 'workspace_wins, cms_wins, last_write_wins',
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
  KEY `idx_t1_mod_sync_profiles_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t1_core_sync_profile_modules
CREATE TABLE IF NOT EXISTS `t1_core_sync_profile_modules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `profile_id` int(10) unsigned NOT NULL,
  `source_tier` varchar(32) NOT NULL DEFAULT 'workspace',
  `target_tier` varchar(32) NOT NULL DEFAULT 'cms',
  `source_module` varchar(64) NOT NULL COMMENT 'Source module name (e.g. tickets, companies, documents)',
  `target_module` varchar(64) NOT NULL COMMENT 'Target module name (e.g. tickets, companies, documents)',
  `direction` varchar(32) NOT NULL DEFAULT 'bidirectional'
    COMMENT 'workspace_to_cms, cms_to_workspace, bidirectional',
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
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_spm_profile` (`profile_id`),
  KEY `idx_spm_modules` (`source_module`, `target_module`),
  CONSTRAINT `fk_spm_profile` FOREIGN KEY (`profile_id`)
    REFERENCES `t1_mod_sync_profiles_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t1_core_sync_profile_fields
CREATE TABLE IF NOT EXISTS `t1_core_sync_profile_fields` (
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
    REFERENCES `t1_core_sync_profile_modules` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t1_core_sync_identity_map (Full Per-Module & Per-Record Cross-Tier Correlation Registry)
CREATE TABLE IF NOT EXISTS `t1_core_sync_identity_map` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `profile_id` int(10) unsigned DEFAULT NULL,
  `source_tier` varchar(32) NOT NULL COMMENT 'Registered source tier slug',
  `source_module_id` int(10) unsigned DEFAULT NULL COMMENT 'Source module ID',
  `source_module` varchar(64) NOT NULL,
  `source_table` varchar(64) DEFAULT NULL COMMENT 'Physical source table e.g. t2_mod_tickets_records',
  `source_record_id` int(10) unsigned NOT NULL,
  `target_tier` varchar(32) NOT NULL COMMENT 'helpdesk, crm, panel, shop',
  `target_module_id` int(10) unsigned DEFAULT NULL COMMENT 'Target module ID (e.g. 2050 for Helpdesk tickets)',
  `target_module` varchar(64) NOT NULL,
  `target_table` varchar(64) DEFAULT NULL COMMENT 'Physical target table e.g. t3_mod_orders_records',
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

-- Table: t1_core_sync_queue_records
CREATE TABLE IF NOT EXISTS `t1_core_sync_queue_records` (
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

-- Table: t1_mod_sync_monitor_records
CREATE TABLE IF NOT EXISTS `t1_mod_sync_monitor_records` (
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

-- Table: t1_core_sync_actors
CREATE TABLE IF NOT EXISTS `t1_core_sync_actors` (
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
CREATE TABLE IF NOT EXISTS `t2_core_sync_actors` LIKE `t1_core_sync_actors`;
CREATE TABLE IF NOT EXISTS `t3_core_sync_actors` LIKE `t1_core_sync_actors`;
CREATE TABLE IF NOT EXISTS `t2_core_sync_identity_map` LIKE `t1_core_sync_identity_map`;
CREATE TABLE IF NOT EXISTS `t3_core_sync_identity_map` LIKE `t1_core_sync_identity_map`;
CREATE TABLE IF NOT EXISTS `t2_mod_sync_profiles_records` LIKE `t1_mod_sync_profiles_records`;
CREATE TABLE IF NOT EXISTS `t3_mod_sync_profiles_records` LIKE `t1_mod_sync_profiles_records`;
CREATE TABLE IF NOT EXISTS `t2_mod_sync_monitor_records` LIKE `t1_mod_sync_monitor_records`;
CREATE TABLE IF NOT EXISTS `t3_mod_sync_monitor_records` LIKE `t1_mod_sync_monitor_records`;
