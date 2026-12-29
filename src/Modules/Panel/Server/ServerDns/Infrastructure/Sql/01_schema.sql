-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/ServerDns - Physical Isolated Schema DDL
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t1_mod_server_dns_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(128) NOT NULL,
  `server_name` varchar(128) DEFAULT NULL,
  `ip_address` varchar(64) NOT NULL,
  `port` int(10) unsigned NOT NULL DEFAULT 53,
  `protocol` varchar(32) NOT NULL DEFAULT 'UDP',
  `provider` varchar(64) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `response_time_ms` int(10) unsigned DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'online',
  `description` text DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_t1_server_dns_name` (`name`),
  KEY `idx_t1_server_dns_srv_name` (`server_name`),
  KEY `idx_t1_server_dns_is_default` (`is_default`),
  KEY `idx_t1_server_dns_status` (`status`),
  KEY `idx_t1_server_dns_created_by` (`created_by`),
  KEY `idx_t1_server_dns_owner` (`owner`),
  KEY `idx_t1_mod_server_dns_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

