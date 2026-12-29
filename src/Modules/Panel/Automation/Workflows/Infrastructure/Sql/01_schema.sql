-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t2_mod_workflows_records` (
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
  KEY `idx_t2_mod_workflows_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_workflow_runs_records` (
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
    FOREIGN KEY (`workflow_id`) REFERENCES `t2_mod_workflows_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t1_mod_workflows_records` LIKE `t2_mod_workflows_records`;

CREATE TABLE IF NOT EXISTS `t3_mod_workflows_records` LIKE `t2_mod_workflows_records`;

CREATE TABLE IF NOT EXISTS `t1_mod_workflow_runs_records` LIKE `t2_mod_workflow_runs_records`;

CREATE TABLE IF NOT EXISTS `t3_mod_workflow_runs_records` LIKE `t2_mod_workflow_runs_records`;
