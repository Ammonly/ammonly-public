-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/MailSmtp - Schema DDL
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_mail_smtp_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `mail_server_id` int(10) unsigned DEFAULT NULL,
  `name` varchar(128) NOT NULL,
  `host` varchar(128) NOT NULL,
  `port` int(10) unsigned NOT NULL DEFAULT 587,
  `security` varchar(32) NOT NULL DEFAULT 'tls',
  `auth_method` varchar(32) NOT NULL DEFAULT 'login',
  `username` varchar(128) NOT NULL,
  `password` varchar(255) NOT NULL,
  `from_email` varchar(128) NOT NULL,
  `from_name` varchar(128) NOT NULL,
  `reply_to_email` varchar(128) DEFAULT NULL,
  `timeout_seconds` int(10) unsigned NOT NULL DEFAULT 30,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Account status',
  `description` text DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_smtp_mail_server` (`mail_server_id`),
  KEY `idx_smtp_is_default` (`is_default`),
  KEY `idx_smtp_status` (`status`),
  KEY `idx_smtp_created_by` (`created_by`),
  KEY `idx_smtp_owner` (`owner`),
  KEY `idx_mail_smtp_special_access` (`special_access`),
  CONSTRAINT `fk_admin_smtp_server`
    FOREIGN KEY (`mail_server_id`) REFERENCES `p_mod_mail_servers_records` (`id`) ON DELETE SET NULL,
  KEY `idx_p_mod_mail_smtp_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier SMTP Account Tables
CREATE TABLE IF NOT EXISTS `h_mod_mail_smtp_records` LIKE `p_mod_mail_smtp_records`;
CREATE TABLE IF NOT EXISTS `s_mod_mail_smtp_records` LIKE `p_mod_mail_smtp_records`;

