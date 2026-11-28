-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Mail - Schema (Part 2: Email Co-Owners Table for CRM Tier)
-- ============================================================================


-- Table: c_mod_emails_records_co_owners
CREATE TABLE IF NOT EXISTS `c_mod_emails_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_eml_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_c_eml_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_c_eml_co_user` (`user_id`,`record_id`),
  KEY `idx_c_eml_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_c_eml_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_emails_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Backward compatibility views
