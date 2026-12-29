-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Contacts - Entities Schema (Module 127)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_contacts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned DEFAULT NULL,
  `is_b2b_verified` tinyint(1) NOT NULL DEFAULT 0,
  `is_b2b_approver` tinyint(1) NOT NULL DEFAULT 0,
  `b2b_role` enum('buyer','approver') NOT NULL DEFAULT 'buyer',
  `first_name` varchar(64) NOT NULL,
  `last_name` varchar(64) NOT NULL,
  `email` varchar(191) NOT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `street` varchar(128) DEFAULT NULL,
  `building_number` varchar(32) DEFAULT NULL,
  `apartment_number` varchar(32) DEFAULT NULL,
  `postal_code` varchar(16) DEFAULT NULL,
  `city` varchar(64) DEFAULT NULL,
  `country_code` varchar(2) NOT NULL DEFAULT '',
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_cms_contacts_company` (`company_id`),
  KEY `idx_cms_contacts_email` (`email`),
  CONSTRAINT `fk_cms_contact_comp` FOREIGN KEY (`company_id`)
    REFERENCES `t3_mod_companies_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_contacts_tags` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id`  INT UNSIGNED NOT NULL COMMENT 'FK to mod_contacts_records.id',
    `tag_id`     INT UNSIGNED NOT NULL COMMENT 'FK to core_tag_value_records.id',
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_cms_contacts_tags_record_tag` (`record_id`, `tag_id`),
    KEY `idx_cms_contacts_tags_tag_record`       (`tag_id`, `record_id`),
    KEY `idx_cms_contacts_tags_record_id`        (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
