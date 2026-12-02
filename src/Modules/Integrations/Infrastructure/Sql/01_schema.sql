-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Integrations - Schema (Part 1)
-- ============================================================================

-- Table: p_mod_integrations_records
CREATE TABLE IF NOT EXISTS `p_mod_integrations_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `driver` varchar(60) NOT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'inactive',
  `setup_status` varchar(30) NOT NULL DEFAULT 'requires_configuration',
  `integration_type` varchar(30) NOT NULL DEFAULT 'api',
  `category` varchar(40) NOT NULL DEFAULT 'security',
  `target_tiers` varchar(64) NOT NULL DEFAULT 'all',
  `api_key` varchar(512) DEFAULT NULL,
  `api_url` varchar(255) DEFAULT NULL,
  `config_parameters` text DEFAULT NULL,
  `documentation_url` varchar(255) DEFAULT NULL,
  `setup_guide` text DEFAULT NULL,
  `last_tested_at` datetime DEFAULT NULL,
  `last_test_status` varchar(30) NOT NULL DEFAULT 'pending',
  `last_test_response` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `ai_user_id` INT(10) UNSIGNED DEFAULT NULL,
  `fallback_integration_id` INT(10) UNSIGNED DEFAULT NULL,
  `ai_model_identifier` VARCHAR(120) DEFAULT NULL,
  `ai_protocol_mode` VARCHAR(32) NOT NULL DEFAULT 'openai_tools_strict',
  `allow_private_network` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `hourly_requests_limit` INT(10) UNSIGNED DEFAULT NULL,
  `daily_tokens_limit` INT(10) UNSIGNED DEFAULT NULL,
  `max_context_turns` SMALLINT(5) UNSIGNED DEFAULT NULL,
  `ai_schema_json` LONGTEXT DEFAULT NULL,
  `ai_hard_policy_json` LONGTEXT DEFAULT NULL,
  `ai_schema_customized` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_integ_status` (`status`),
  KEY `idx_integ_setup_status` (`setup_status`),
  KEY `idx_integ_driver` (`driver`),
  KEY `idx_integ_category` (`category`),
  KEY `idx_integ_created_at` (`created_at` DESC),
  KEY `idx_p_mod_integrations_records_shared` (`is_shared`),
  KEY `idx_integ_ai_user` (`ai_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_integrations_records` LIKE `p_mod_integrations_records`;
CREATE TABLE IF NOT EXISTS `c_mod_integrations_records` LIKE `p_mod_integrations_records`;
CREATE TABLE IF NOT EXISTS `s_mod_integrations_records` LIKE `p_mod_integrations_records`;

-- Table: p_mod_import_jobs_records
CREATE TABLE IF NOT EXISTS `p_mod_import_jobs_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `module_name` varchar(64) NOT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total_rows` int(10) unsigned NOT NULL DEFAULT 0,
  `processed_rows` int(10) unsigned NOT NULL DEFAULT 0,
  `success_rows` int(10) unsigned NOT NULL DEFAULT 0,
  `error_rows` int(10) unsigned NOT NULL DEFAULT 0,
  `status` enum('pending','processing','completed','failed') NOT NULL DEFAULT 'pending',
  `mapping_config` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`mapping_config`)),
  `error_log` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`error_log`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  PRIMARY KEY (`id`),
  KEY `idx_import_job_module` (`module_name`),
  KEY `idx_import_job_status` (`status`,`created_at` DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_import_jobs_records` LIKE `p_mod_import_jobs_records`;
CREATE TABLE IF NOT EXISTS `c_mod_import_jobs_records` LIKE `p_mod_import_jobs_records`;
CREATE TABLE IF NOT EXISTS `s_mod_import_jobs_records` LIKE `p_mod_import_jobs_records`;
