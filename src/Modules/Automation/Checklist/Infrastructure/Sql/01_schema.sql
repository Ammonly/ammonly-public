-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Checklist (#108) - Multi-Tier Schema (DDL)
-- ============================================================================

-- Table 1: Checklist Definitions (c_mod_checklist_records)
CREATE TABLE IF NOT EXISTS `c_mod_checklist_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `task_code` varchar(64) NOT NULL,
  `name` varchar(255) NOT NULL,
  `target_module` varchar(64) NOT NULL,
  `stage_field` varchar(64) NOT NULL DEFAULT 'status',
  `stage_value` varchar(64) NOT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `depends_on_id` int(10) unsigned DEFAULT NULL,
  `enforcement_mode` varchar(24) NOT NULL DEFAULT 'optional',
  `weight` smallint(5) unsigned NOT NULL DEFAULT 10,
  `sort_order` int(11) NOT NULL DEFAULT 10,
  `hint_text` text DEFAULT NULL,
  `stage_hint_text` text DEFAULT NULL,
  `visibility_conditions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`visibility_conditions`)),
  `completion_conditions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`completion_conditions`)),
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_chk_task_code` (`task_code`),
  KEY `idx_chk_module_stage` (`target_module`,`special_access`,`is_active`,`stage_field`,`stage_value`,`sort_order`),
  KEY `idx_chk_parent` (`parent_id`),
  KEY `idx_chk_depends` (`depends_on_id`),
  KEY `idx_chk_owner` (`owner`),
  KEY `idx_chk_created_by` (`created_by`),
  KEY `idx_c_mod_checklist_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table 2: Persistent Checklist Execution Relations (c_rel_checklist_records)
CREATE TABLE IF NOT EXISTS `c_rel_checklist_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `target_module` varchar(64) NOT NULL,
  `target_record_id` int(10) unsigned NOT NULL,
  `checklist_id` int(10) unsigned NOT NULL,
  `execution_status` varchar(24) NOT NULL DEFAULT 'completed' COMMENT 'completed | revoked',
  `is_completed` tinyint(1) NOT NULL DEFAULT 1,
  `stage_field` varchar(64) NOT NULL,
  `stage_value` varchar(64) NOT NULL,
  `item_title_snapshot` varchar(255) NOT NULL,
  `weight_snapshot` smallint(5) unsigned NOT NULL DEFAULT 10,
  `completion_note` varchar(500) DEFAULT NULL,
  `completed_by` int(10) unsigned DEFAULT NULL,
  `completed_at` datetime(6) DEFAULT NULL,
  `revoked_by` int(10) unsigned DEFAULT NULL,
  `revoked_at` datetime(6) DEFAULT NULL,
  `execution_count` int(10) unsigned NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_rel_chk_record_item` (`target_module`,`target_record_id`,`checklist_id`),
  KEY `idx_rel_chk_record_lookup` (`target_module`,`target_record_id`,`special_access`,`is_completed`,`updated_at`),
  KEY `idx_rel_chk_checklist_id` (`checklist_id`),
  KEY `idx_rel_chk_completed_by` (`completed_by`),
  CONSTRAINT `fk_rel_chk_definition`
    FOREIGN KEY (`checklist_id`) REFERENCES `c_mod_checklist_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical tables for all 4 tiers (Single-DB 4-Tier Isolation)
CREATE TABLE IF NOT EXISTS `p_mod_checklist_records` LIKE `c_mod_checklist_records`;
CREATE TABLE IF NOT EXISTS `h_mod_checklist_records` LIKE `c_mod_checklist_records`;
CREATE TABLE IF NOT EXISTS `s_mod_checklist_records` LIKE `c_mod_checklist_records`;

CREATE TABLE IF NOT EXISTS `p_rel_checklist_records` LIKE `c_rel_checklist_records`;
CREATE TABLE IF NOT EXISTS `h_rel_checklist_records` LIKE `c_rel_checklist_records`;
CREATE TABLE IF NOT EXISTS `s_rel_checklist_records` LIKE `c_rel_checklist_records`;
