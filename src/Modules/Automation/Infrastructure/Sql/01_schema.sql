-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Automation - Schema (Part 1)
-- ============================================================================

-- Table: p_mod_cron_records
CREATE TABLE IF NOT EXISTS `p_mod_cron_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) NOT NULL,
  `label` varchar(128) NOT NULL,
  `command_class` varchar(255) NOT NULL,
  `expression` varchar(64) NOT NULL DEFAULT '*/5 * * * *',
  `timeout_seconds` int(10) unsigned NOT NULL DEFAULT 300,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `description` text DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `is_running` tinyint(1) NOT NULL DEFAULT 0,
  `last_run_at` datetime(6) DEFAULT NULL,
  `next_run_at` datetime(6) DEFAULT NULL,
  `last_status` tinyint(1) DEFAULT NULL,
  `last_duration_ms` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cron_name` (`name`),
  KEY `idx_cron_active_next_run` (`is_active`,`next_run_at`),
  KEY `idx_cron_status` (`status`),
  KEY `idx_cron_created_by` (`created_by`),
  KEY `idx_cron_owner` (`owner`),
  KEY `idx_cron_is_running` (`is_running`),
  KEY `idx_cron_last_status` (`last_status`),
  KEY `idx_cron_special_access` (`special_access`),
  KEY `idx_p_mod_cron_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_mod_queue_records
CREATE TABLE IF NOT EXISTS `p_mod_queue_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_type` varchar(64) NOT NULL,
  `label` varchar(128) NOT NULL,
  `name` varchar(128) NOT NULL DEFAULT '',
  `status` varchar(32) NOT NULL DEFAULT 'pending',
  `description` text DEFAULT NULL,
  `payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`payload`)),
  `progress_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `total_items` int(10) unsigned NOT NULL DEFAULT 0,
  `processed_items` int(10) unsigned NOT NULL DEFAULT 0,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `max_attempts` tinyint(3) unsigned NOT NULL DEFAULT 3,
  `heartbeat_at` datetime(6) DEFAULT NULL,
  `started_at` datetime(6) DEFAULT NULL,
  `completed_at` datetime(6) DEFAULT NULL,
  `failed_at` datetime(6) DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  `output_log` longtext DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL,
  `owner` int(10) unsigned NOT NULL,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_queue_name` (`name`),
  KEY `idx_queue_status_heartbeat` (`status`,`heartbeat_at`),
  KEY `idx_queue_pending_fetch` (`status`,`id`),
  KEY `idx_queue_job_type` (`job_type`),
  KEY `idx_queue_created_at` (`created_at`),
  KEY `idx_queue_created_by` (`created_by`),
  KEY `idx_queue_owner` (`owner`),
  KEY `idx_queue_special_access` (`special_access`),
  KEY `idx_p_mod_queue_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_workflows_records
CREATE TABLE IF NOT EXISTS `c_mod_workflows_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `target_module` varchar(64) NOT NULL,
  `trigger_type` varchar(32) NOT NULL DEFAULT 'after_create',
  `execution_frequency` varchar(32) NOT NULL DEFAULT 'always',
  `execution_mode` varchar(16) NOT NULL DEFAULT 'automatic' COMMENT 'Execution mode (disabled, manual, automatic)',
  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Workflow status (active, inactive)',
  `description` text DEFAULT NULL,
  `graph_data` longtext DEFAULT NULL COMMENT 'Raw Drawflow graph JSON payload',
  `compiled_flow` longtext DEFAULT NULL COMMENT 'Optimized DAG execution tree JSON',
  `total_runs` int(10) unsigned NOT NULL DEFAULT 0,
  `last_run_at` datetime DEFAULT NULL,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `is_active` tinyint(1) GENERATED ALWAYS AS (if(`status` = 'active',1,0)) VIRTUAL,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_wf_module_trigger` (`target_module`,`trigger_type`,`execution_mode`,`special_access`,`status`),
  KEY `idx_wf_status` (`special_access`,`status`,`execution_mode`),
  KEY `idx_wf_owner` (`owner`),
  KEY `idx_wf_created_by` (`created_by`),
  KEY `idx_c_mod_workflows_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_workflow_runs_records
CREATE TABLE IF NOT EXISTS `c_mod_workflow_runs_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `workflow_id` int(10) unsigned NOT NULL,
  `record_id` int(10) unsigned DEFAULT NULL,
  `trigger_type` varchar(32) NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'success',
  `execution_time_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `started_at` datetime(6) DEFAULT NULL,
  `heartbeat_at` datetime(6) DEFAULT NULL,
  `progress_step` varchar(160) DEFAULT NULL,
  `aborted_by` int(10) unsigned DEFAULT NULL,
  `context_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`context_snapshot`)),
  `error_message` text DEFAULT NULL,
  `executed_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_wf_runs_idempotency` (`workflow_id`,`record_id`),
  KEY `idx_wf_runs_active_status` (`workflow_id`,`status`,`heartbeat_at`),
  KEY `idx_wf_runs_wf_executed` (`workflow_id`,`executed_at` DESC),
  KEY `idx_wf_runs_date` (`executed_at` DESC),
  CONSTRAINT `fk_wf_runs_workflow`
    FOREIGN KEY (`workflow_id`) REFERENCES `c_mod_workflows_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_logs_cron_records
CREATE TABLE IF NOT EXISTS `p_logs_cron_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `job_id` int(10) unsigned NOT NULL,
  `status` tinyint(1) NOT NULL,
  `duration_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `memory_peak_bytes` bigint(20) unsigned NOT NULL DEFAULT 0,
  `output_log` longtext DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_logs_cron_job_id` (`job_id`),
  KEY `idx_logs_cron_status` (`status`),
  KEY `idx_logs_cron_special_access` (`special_access`),
  KEY `idx_logs_cron_created_at` (`created_at`),
  KEY `idx_logs_cron_job_created` (`job_id`, `created_at` DESC),
  KEY `idx_logs_cron_job_status_time` (`job_id`, `status`, `created_at`),
  CONSTRAINT `fk_logs_cron_job` FOREIGN KEY (`job_id`)
    REFERENCES `p_mod_cron_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Physical tables for all 4 tiers
CREATE TABLE IF NOT EXISTS `h_mod_cron_records` LIKE `p_mod_cron_records`;
CREATE TABLE IF NOT EXISTS `c_mod_cron_records` LIKE `p_mod_cron_records`;
CREATE TABLE IF NOT EXISTS `s_mod_cron_records` LIKE `p_mod_cron_records`;

CREATE TABLE IF NOT EXISTS `h_mod_queue_records` LIKE `p_mod_queue_records`;
CREATE TABLE IF NOT EXISTS `c_mod_queue_records` LIKE `p_mod_queue_records`;
CREATE TABLE IF NOT EXISTS `s_mod_queue_records` LIKE `p_mod_queue_records`;

CREATE TABLE IF NOT EXISTS `p_mod_workflows_records` LIKE `c_mod_workflows_records`;
CREATE TABLE IF NOT EXISTS `h_mod_workflows_records` LIKE `c_mod_workflows_records`;
CREATE TABLE IF NOT EXISTS `s_mod_workflows_records` LIKE `c_mod_workflows_records`;

CREATE TABLE IF NOT EXISTS `p_mod_workflow_runs_records` LIKE `c_mod_workflow_runs_records`;
CREATE TABLE IF NOT EXISTS `h_mod_workflow_runs_records` LIKE `c_mod_workflow_runs_records`;
CREATE TABLE IF NOT EXISTS `s_mod_workflow_runs_records` LIKE `c_mod_workflow_runs_records`;

CREATE TABLE IF NOT EXISTS `h_logs_cron_records` LIKE `p_logs_cron_records`;
CREATE TABLE IF NOT EXISTS `c_logs_cron_records` LIKE `p_logs_cron_records`;
CREATE TABLE IF NOT EXISTS `s_logs_cron_records` LIKE `p_logs_cron_records`;
