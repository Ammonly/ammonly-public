-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Dav - Schema (Part 1)
-- ============================================================================

-- Table: t2_mod_dav_devices
CREATE TABLE IF NOT EXISTS `t2_mod_dav_devices` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL COMMENT 'Owner user reference',
  `device_name` varchar(128) NOT NULL COMMENT 'Display label (e.g. iPhone 15 Pro, Pixel 8)',
  `device_type` varchar(32) NOT NULL DEFAULT 'ios' COMMENT 'ios, android, macos, other',
  `sync_token` varchar(64) NOT NULL COMMENT 'SHA-256 hash of secret pairing token',
  `token_expires_at` datetime DEFAULT NULL COMMENT 'Short-lived onboarding token expiration timestamp',
  `last_sync_at` datetime DEFAULT NULL COMMENT 'Last synchronization timestamp',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `owner` INT(11) UNSIGNED DEFAULT NULL,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_dav_devices_sync_token` (`sync_token`),
  KEY `idx_dav_devices_user_access` (`user_id`,`special_access`),
  CONSTRAINT `fk_dav_devices_user` FOREIGN KEY (`user_id`) REFERENCES `t2_mod_users_records` (`id`),
  KEY `idx_t2_mod_dav_devices_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views
