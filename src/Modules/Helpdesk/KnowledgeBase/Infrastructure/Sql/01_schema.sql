-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: KnowledgeBase - Schema (Module 2101)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_knowledge_base_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `article_no` varchar(64) NOT NULL,
  `title` varchar(255) NOT NULL,
  `slug` varchar(255) DEFAULT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `category` varchar(64) NOT NULL DEFAULT 'general',
  `article_status` varchar(32) NOT NULL DEFAULT 'published',
  `visibility_scope` varchar(32) NOT NULL DEFAULT 'public_helpdesk',
  `language_code` varchar(16) NOT NULL DEFAULT 'pl',
  `summary` text DEFAULT NULL,
  `symptom_description` text DEFAULT NULL,
  `cause_description` text DEFAULT NULL,
  `solution_content` longtext DEFAULT NULL,
  `tags` text DEFAULT NULL,
  `views_count` int(10) unsigned NOT NULL DEFAULT 0,
  `helpful_yes_count` int(10) unsigned NOT NULL DEFAULT 0,
  `helpful_no_count` int(10) unsigned NOT NULL DEFAULT 0,
  `avg_rating` decimal(3,2) DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_kb_article_no` (`article_no`),
  KEY `idx_h_kb_parent` (`parent_id`),
  KEY `idx_h_kb_category` (`category`),
  KEY `idx_h_kb_status_vis` (`article_status`, `visibility_scope`),
  KEY `idx_h_kb_special_access` (`special_access`),
  CONSTRAINT `fk_h_kb_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `h_mod_knowledge_base_records` (`id`) ON DELETE SET NULL,
  KEY `idx_h_mod_knowledge_base_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_knowledge_base_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_kb_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_h_kb_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_h_kb_co_user` (`user_id`),
  KEY `idx_h_kb_co_structure` (`structure_id`),
  CONSTRAINT `fk_h_kb_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `h_mod_knowledge_base_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
