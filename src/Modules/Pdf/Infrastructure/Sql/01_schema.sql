-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Pdf - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_pdf_template_records
CREATE TABLE IF NOT EXISTS `c_mod_pdf_template_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `name` varchar(128) NOT NULL,
  `target_module` varchar(64) NOT NULL DEFAULT 'global',
  `category` varchar(64) NOT NULL DEFAULT 'document',
  `template_scope` varchar(32) NOT NULL DEFAULT 'record',
  `page_format` varchar(16) NOT NULL DEFAULT 'A4',
  `page_orientation` varchar(16) NOT NULL DEFAULT 'portrait',
  `margin_top` smallint(5) unsigned NOT NULL DEFAULT 15,
  `margin_bottom` smallint(5) unsigned NOT NULL DEFAULT 15,
  `margin_left` smallint(5) unsigned NOT NULL DEFAULT 15,
  `margin_right` smallint(5) unsigned NOT NULL DEFAULT 15,
  `header_html` mediumtext DEFAULT NULL,
  `footer_html` mediumtext DEFAULT NULL,
  `body_html` longtext NOT NULL,
  `blocks_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`blocks_json`)),
  `css_styles` mediumtext DEFAULT NULL,
  `filename_pattern` varchar(255) NOT NULL DEFAULT 'document_{{ record.id }}.pdf',
  `watermark_text` varchar(128) DEFAULT NULL,
  `language_code` varchar(12) NOT NULL DEFAULT 'pl',
  `description` text DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Template status (active, inactive)',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL,
  `owner` int(10) unsigned NOT NULL,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pdf_tpl_code_lang` (`code`,`language_code`),
  KEY `idx_pdf_tpl_target_module` (`target_module`),
  KEY `idx_pdf_tpl_category` (`category`),
  KEY `idx_pdf_tpl_language` (`language_code`),
  KEY `idx_pdf_tpl_status` (`special_access`,`status`),
  KEY `idx_pdf_tpl_created_by` (`created_by`),
  KEY `idx_pdf_tpl_owner` (`owner`),
  CONSTRAINT `fk_pdf_tpl_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_pdf_tpl_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  KEY `idx_c_mod_pdf_template_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_pdf_template_versions_records
CREATE TABLE IF NOT EXISTS `c_mod_pdf_template_versions_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `template_id` int(10) unsigned NOT NULL,
  `version_number` int(10) unsigned NOT NULL DEFAULT 1,
  `change_summary` varchar(255) DEFAULT NULL,
  `blocks_json` longtext DEFAULT NULL,
  `body_html` longtext NOT NULL,
  `header_html` text DEFAULT NULL,
  `footer_html` text DEFAULT NULL,
  `css_styles` text DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_pdf_tpl_ver_tpl` (`template_id`,`version_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_pdf_queue_records
CREATE TABLE IF NOT EXISTS `c_mod_pdf_queue_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `template_id` int(10) unsigned NOT NULL,
  `module_name` varchar(64) NOT NULL,
  `record_ids_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    COMMENT 'Array of record IDs to batch render' CHECK (json_valid(`record_ids_json`)),
  `status` varchar(32) NOT NULL DEFAULT 'pending' COMMENT 'pending, processing, completed, failed',
  `total_count` int(10) unsigned NOT NULL DEFAULT 0,
  `processed_count` int(10) unsigned NOT NULL DEFAULT 0,
  `progress_percent` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `result_zip_path` varchar(512) DEFAULT NULL,
  `download_hash` varchar(64) DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  `scheduled_at` datetime(6) DEFAULT NULL,
  `started_at` datetime(6) DEFAULT NULL,
  `completed_at` datetime(6) DEFAULT NULL,
  `actor_tier_id` tinyint(3) unsigned NOT NULL DEFAULT 3 COMMENT '1=panel, 2=helpdesk, 3=crm, 4=shop',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pdf_q_hash` (`download_hash`),
  KEY `idx_pdf_q_template` (`template_id`),
  KEY `idx_pdf_q_status` (`status`,`scheduled_at`),
  KEY `idx_pdf_q_user` (`created_by`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_pdf_verification_records
CREATE TABLE IF NOT EXISTS `c_mod_pdf_verification_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `document_hash` varchar(64) NOT NULL COMMENT 'SHA-256 unique verification hash',
  `template_id` int(10) unsigned NOT NULL,
  `module_name` varchar(64) NOT NULL,
  `record_id` int(10) unsigned NOT NULL,
  `filename` varchar(255) NOT NULL,
  `checksum_sha256` varchar(64) NOT NULL,
  `verified_count` int(10) unsigned NOT NULL DEFAULT 0,
  `first_verified_at` datetime(6) DEFAULT NULL,
  `last_verified_at` datetime(6) DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_pdf_verif_hash` (`document_hash`),
  KEY `idx_pdf_verif_record` (`module_name`,`record_id`),
  KEY `idx_pdf_verif_template` (`template_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views

-- Physical tables for all 4 tiers
CREATE TABLE IF NOT EXISTS `p_mod_pdf_template_records` LIKE `c_mod_pdf_template_records`;
CREATE TABLE IF NOT EXISTS `h_mod_pdf_template_records` LIKE `c_mod_pdf_template_records`;
CREATE TABLE IF NOT EXISTS `s_mod_pdf_template_records` LIKE `c_mod_pdf_template_records`;
CREATE TABLE IF NOT EXISTS `p_mod_pdf_template_versions_records` LIKE `c_mod_pdf_template_versions_records`;
CREATE TABLE IF NOT EXISTS `h_mod_pdf_template_versions_records` LIKE `c_mod_pdf_template_versions_records`;
CREATE TABLE IF NOT EXISTS `s_mod_pdf_template_versions_records` LIKE `c_mod_pdf_template_versions_records`;
CREATE TABLE IF NOT EXISTS `p_mod_pdf_queue_records` LIKE `c_mod_pdf_queue_records`;
CREATE TABLE IF NOT EXISTS `h_mod_pdf_queue_records` LIKE `c_mod_pdf_queue_records`;
CREATE TABLE IF NOT EXISTS `s_mod_pdf_queue_records` LIKE `c_mod_pdf_queue_records`;
CREATE TABLE IF NOT EXISTS `p_mod_pdf_verification_records` LIKE `c_mod_pdf_verification_records`;
CREATE TABLE IF NOT EXISTS `h_mod_pdf_verification_records` LIKE `c_mod_pdf_verification_records`;
CREATE TABLE IF NOT EXISTS `s_mod_pdf_verification_records` LIKE `c_mod_pdf_verification_records`;


