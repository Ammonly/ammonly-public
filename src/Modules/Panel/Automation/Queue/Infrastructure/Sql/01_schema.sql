-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_mod_queue_records` (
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
  `result_url` varchar(255) DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL,
  `owner` int(10) unsigned NOT NULL,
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
  KEY `idx_t1_mod_queue_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_queue_records` LIKE `t1_mod_queue_records`;

CREATE TABLE IF NOT EXISTS `t3_mod_queue_records` LIKE `t1_mod_queue_records`;
