-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_logs_cron_records` (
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
    REFERENCES `t1_mod_cron_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_logs_cron_records` LIKE `t1_logs_cron_records`;

CREATE TABLE IF NOT EXISTS `t3_logs_cron_records` LIKE `t1_logs_cron_records`;
