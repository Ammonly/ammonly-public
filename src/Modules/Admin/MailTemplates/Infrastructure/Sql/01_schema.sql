-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/MailTemplates - Schema DDL
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_mail_template_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `name` varchar(128) NOT NULL,
  `category` varchar(64) NOT NULL DEFAULT 'general',
  `subject` varchar(255) NOT NULL,
  `body_html` longtext DEFAULT NULL,
  `body_text` text DEFAULT NULL,
  `blocks_json` longtext DEFAULT NULL,
  `css_styles` mediumtext DEFAULT NULL,
  `smtp_id` int(10) unsigned DEFAULT NULL,
  `language_code` varchar(12) NOT NULL DEFAULT 'en',
  `available_variables` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`available_variables`)),
  `dispatch_mode` varchar(32) NOT NULL DEFAULT 'automatic',
  `description` text DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Template status (active, inactive)',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_mail_tpl_code_lang` (`code`,`language_code`),
  KEY `idx_mail_tpl_category` (`category`),
  KEY `idx_mail_tpl_smtp_id` (`smtp_id`),
  KEY `idx_mail_tpl_language` (`language_code`),
  KEY `idx_mail_tpl_dispatch` (`dispatch_mode`),
  KEY `idx_mail_tpl_status` (`special_access`,`status`),
  KEY `idx_mail_tpl_created_by` (`created_by`),
  KEY `idx_mail_tpl_owner` (`owner`),
  CONSTRAINT `fk_admin_mail_tpl_smtp`
    FOREIGN KEY (`smtp_id`) REFERENCES `p_mod_mail_smtp_records` (`id`) ON DELETE SET NULL,
  KEY `idx_p_mod_mail_template_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Email Template Tables
CREATE TABLE IF NOT EXISTS `h_mod_mail_template_records` LIKE `p_mod_mail_template_records`;
CREATE TABLE IF NOT EXISTS `c_mod_mail_template_records` LIKE `p_mod_mail_template_records`;
CREATE TABLE IF NOT EXISTS `s_mod_mail_template_records` LIKE `p_mod_mail_template_records`;
