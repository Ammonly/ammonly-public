-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/MailQueue - Schema DDL
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_mail_queue_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL DEFAULT '',
  `template_id` int(10) unsigned DEFAULT NULL,
  `smtp_id` int(10) unsigned NOT NULL,
  `recipient_email` varchar(255) NOT NULL,
  `recipient_name` varchar(128) DEFAULT NULL,
  `cc_emails` text DEFAULT NULL,
  `bcc_emails` text DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `body_html` longtext NOT NULL,
  `body_text` text DEFAULT NULL,
  `attachments_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attachments_json`)),
  `status` varchar(32) NOT NULL DEFAULT 'pending',
  `priority` varchar(32) NOT NULL DEFAULT 'normal',
  `dispatch_mode` varchar(32) NOT NULL DEFAULT 'automatic',
  `attempts_count` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `max_attempts` tinyint(3) unsigned NOT NULL DEFAULT 3,
  `last_error` text DEFAULT NULL,
  `scheduled_at` datetime(6) DEFAULT NULL,
  `sent_at` datetime(6) DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_mail_queue_name` (`name`),
  KEY `idx_mail_queue_status_prio` (`status`,`priority`),
  KEY `idx_mail_queue_scheduled` (`status`,`scheduled_at`),
  KEY `idx_mail_queue_dispatch` (`status`,`dispatch_mode`),
  KEY `idx_mail_queue_worker` (`status`,`dispatch_mode`,`scheduled_at`,`priority`),
  KEY `idx_mail_queue_recipient` (`recipient_email`),
  KEY `idx_mail_queue_smtp` (`smtp_id`),
  KEY `idx_mail_queue_created_by` (`created_by`),
  KEY `idx_mail_queue_owner` (`owner`),
  KEY `fk_mail_q_tpl` (`template_id`),
  KEY `idx_mail_queue_special_access` (`special_access`),
  CONSTRAINT `fk_admin_mail_q_smtp`
    FOREIGN KEY (`smtp_id`) REFERENCES `p_mod_mail_smtp_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_admin_mail_q_tpl`
    FOREIGN KEY (`template_id`) REFERENCES `p_mod_mail_template_records` (`id`) ON DELETE SET NULL,
  KEY `idx_p_mod_mail_queue_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Mail Queue Tables
CREATE TABLE IF NOT EXISTS `h_mod_mail_queue_records` LIKE `p_mod_mail_queue_records`;
CREATE TABLE IF NOT EXISTS `s_mod_mail_queue_records` LIKE `p_mod_mail_queue_records`;

