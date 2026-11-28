-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Notifications - Schema (Module 1050, All 4 Tiers)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_notifications_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(180) NOT NULL,
  `type` varchar(32) NOT NULL DEFAULT 'info' COMMENT 'info, promo, success, warning, danger, security',
  `display_mode` varchar(32) NOT NULL DEFAULT 'banner' COMMENT 'banner, bell, both',
  `message` text DEFAULT NULL,
  `pill_text` varchar(64) DEFAULT NULL,
  `cta_label` varchar(80) DEFAULT NULL,
  `target_url` varchar(255) DEFAULT NULL,
  `language_code` varchar(10) NOT NULL DEFAULT '*' COMMENT '*, pl, en, de',
  `view_access` varchar(32) NOT NULL DEFAULT 'guest' COMMENT 'guest, public, private, guest_only',
  `publish_up` datetime DEFAULT NULL,
  `publish_down` datetime DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_ntf_owner_read` (`owner`, `is_read`),
  KEY `idx_ntf_type` (`type`),
  KEY `idx_ntf_status` (`special_access`, `status`),
  KEY `idx_ntf_active_schedule` (`special_access`, `display_mode`, `language_code`, `sort_order`, `id`),
  KEY `idx_ntf_created_at` (`created_at` DESC),
  KEY `idx_p_mod_notifications_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_notifications_records` LIKE `p_mod_notifications_records`;
CREATE TABLE IF NOT EXISTS `c_mod_notifications_records` LIKE `p_mod_notifications_records`;
CREATE TABLE IF NOT EXISTS `s_mod_notifications_records` LIKE `p_mod_notifications_records`;
