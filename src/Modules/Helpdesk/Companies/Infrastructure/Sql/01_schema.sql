-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Companies - Schema
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_companies_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL COMMENT 'Company name',
  `short_name` varchar(128) DEFAULT NULL COMMENT 'Short name',
  `logo_url` varchar(255) DEFAULT NULL COMMENT 'Company logo image URL',
  `tax_identifier` varchar(64) DEFAULT NULL COMMENT 'Tax identification number (NIP/KRS/VAT ID)',
  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Company status picklist',
  `categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`categories`)),
  `tags` text DEFAULT NULL COMMENT 'JSON array of assigned user tags',
  `website` varchar(255) DEFAULT NULL COMMENT 'Website URL',
  `domains` text DEFAULT NULL COMMENT 'Associated internet domains for company recognition',
  `email` varchar(128) DEFAULT NULL COMMENT 'Primary email address',
  `secondary_email` varchar(128) DEFAULT NULL COMMENT 'Secondary email address',
  `phone` varchar(64) DEFAULT NULL COMMENT 'Primary phone number',
  `secondary_phone` varchar(64) DEFAULT NULL COMMENT 'Secondary phone number',
  `address_street` varchar(255) DEFAULT NULL COMMENT 'Street name',
  `address_building_number` varchar(32) DEFAULT NULL COMMENT 'Building number',
  `address_apartment_number` varchar(32) DEFAULT NULL COMMENT 'Apartment / suite number',
  `address_postal_code` varchar(32) DEFAULT NULL COMMENT 'Postal / zip code',
  `address_city` varchar(128) DEFAULT NULL COMMENT 'City',
  `address_country` varchar(64) DEFAULT NULL COMMENT 'Country',
  `address_latitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical latitude',
  `address_longitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical longitude',
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'Parent company record ID',
  `locale` varchar(12) NOT NULL DEFAULT 'pl' COMMENT 'Language locale',
  `description` text DEFAULT NULL COMMENT 'Notes and description',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Pinned record flag',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_h_companies_name` (`name`),
  KEY `idx_h_companies_parent` (`parent_id`),
  KEY `idx_h_companies_tax_id` (`tax_identifier`),
  KEY `idx_h_companies_status` (`status`),
  KEY `idx_h_companies_email` (`email`),
  KEY `idx_h_companies_phone` (`phone`),
  KEY `idx_h_companies_pinned` (`is_pinned`,`id`),
  KEY `idx_h_companies_special_access` (`special_access`),
  KEY `idx_h_companies_owner` (`owner`),
  KEY `idx_h_companies_created_at` (`created_at`),
  KEY `idx_h_mod_companies_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_companies_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_cmp_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_h_cmp_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_h_cmp_co_user` (`user_id`),
  KEY `idx_h_cmp_co_structure` (`structure_id`),
  CONSTRAINT `fk_h_cmp_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `h_mod_companies_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
