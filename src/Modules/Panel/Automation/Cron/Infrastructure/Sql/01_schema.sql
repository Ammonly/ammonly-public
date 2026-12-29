-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_mod_cron_records` (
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
  KEY `idx_t1_mod_cron_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_cron_records` LIKE `t1_mod_cron_records`;

CREATE TABLE IF NOT EXISTS `t3_mod_cron_records` LIKE `t1_mod_cron_records`;
