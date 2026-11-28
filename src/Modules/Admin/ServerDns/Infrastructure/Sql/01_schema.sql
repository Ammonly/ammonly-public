-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/ServerDns - Physical Isolated Schema DDL
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_server_dns_records` (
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
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_p_server_dns_name` (`name`),
  KEY `idx_p_server_dns_srv_name` (`server_name`),
  KEY `idx_p_server_dns_is_default` (`is_default`),
  KEY `idx_p_server_dns_status` (`status`),
  KEY `idx_p_server_dns_created_by` (`created_by`),
  KEY `idx_p_server_dns_owner` (`owner`),
  KEY `idx_p_server_dns_special_access` (`special_access`),
  KEY `idx_p_mod_server_dns_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Predefined Baseline Data: Top 5 Global DNS Resolvers
-- ============================================================================
INSERT INTO `p_mod_server_dns_records`
  (`id`, `name`, `server_name`, `ip_address`, `port`, `protocol`, `provider`, `is_default`, `special_access`,
   `status`, `description`)
VALUES
  (1, 'Cloudflare Primary DNS', 'Cloudflare Primary DNS', '1.1.1.1', 53, 'UDP', 'Cloudflare', 1, 1, 'online',
   'Fastest public DNS resolver with strict privacy focus and DNS-over-HTTPS/TLS support.'),
  (2, 'Cloudflare Secondary DNS', 'Cloudflare Secondary DNS', '1.0.0.1', 53, 'UDP', 'Cloudflare', 0, 1, 'online',
   'Cloudflare secondary anycast DNS resolver for high availability and redundancy.'),
  (3, 'Google Public DNS Primary', 'Google Public DNS Primary', '8.8.8.8', 53, 'UDP', 'Google', 0, 1, 'online',
   'Global public DNS service provided by Google with high availability and speed.'),
  (4, 'Google Public DNS Secondary', 'Google Public DNS Secondary', '8.8.4.4', 53, 'UDP', 'Google', 0, 1, 'online',
   'Google secondary anycast DNS resolver for fallback and load balancing.'),
  (5, 'Quad9 Secure DNS', 'Quad9 Secure DNS', '9.9.9.9', 53, 'UDP', 'Quad9', 0, 1, 'online',
   'Security-focused recursive DNS with automated real-time malware and phishing blocking.'),
  (6, 'Cisco OpenDNS Home', 'Cisco OpenDNS Home', '208.67.222.222', 53, 'UDP', 'Cisco OpenDNS', 0, 1, 'online',
   'High-reliability enterprise and consumer recursive DNS service by Cisco.'),
  (7, 'AdGuard DNS Primary', 'AdGuard DNS Primary', '94.140.14.14', 53, 'UDP', 'AdGuard', 0, 1, 'online',
   'Privacy-oriented DNS resolver with built-in ad, tracker, and malicious domain blocking.')
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `server_name` = VALUES(`server_name`),
  `ip_address` = VALUES(`ip_address`),
  `provider` = VALUES(`provider`),
  `description` = VALUES(`description`);

