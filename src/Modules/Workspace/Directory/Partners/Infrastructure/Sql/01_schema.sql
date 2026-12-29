-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Partners - Schema (Part 1)
-- ============================================================================

-- Table: t2_mod_partners_records
CREATE TABLE IF NOT EXISTS `t2_mod_partners_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL COMMENT 'Partner organization name',
  `short_name` varchar(128) DEFAULT NULL COMMENT 'Partner short name',
  `logo_url` varchar(255) DEFAULT NULL COMMENT 'Partner logo image URL',
  `tax_identifier` varchar(64) DEFAULT NULL COMMENT 'Tax identification number (NIP/KRS/VAT ID)',
  `status` varchar(32) NOT NULL DEFAULT 'lead' COMMENT 'Partner status picklist (lead, active, lost, inactive)',
  `categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'JSON array of selected product and service category paths' CHECK (json_valid(`categories`)),
  `tags` text DEFAULT NULL COMMENT 'JSON array of assigned user tags',
  `website` varchar(255) DEFAULT NULL COMMENT 'Website URL',
  `domains` text DEFAULT NULL COMMENT 'Associated internet domains for partner recognition',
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
  `address_latitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical latitude (WGS-84)',
  `address_longitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical longitude (WGS-84)',
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'Parent partner organization ID',
  `locale` varchar(12) NOT NULL DEFAULT 'pl' COMMENT 'Language locale (pl, en)',
  `description` text DEFAULT NULL COMMENT 'Partnership terms, notes and description',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Pinned record flag',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) COMMENT 'Creation timestamp',
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6) COMMENT 'Last update',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'User ID who created the record',
  `owner` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'User ID of the record owner',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_partners_name` (`name`),
  KEY `idx_partners_parent` (`parent_id`),
  KEY `idx_partners_tax_id` (`tax_identifier`),
  KEY `idx_partners_status` (`status`),
  KEY `idx_partners_email` (`email`),
  KEY `idx_partners_phone` (`phone`),
  KEY `idx_partners_pinned` (`is_pinned`,`id`),
  KEY `idx_partners_owner` (`owner`),
  KEY `idx_partners_created_at` (`created_at`),
  KEY `idx_partners_coordinates` (`address_latitude`,`address_longitude`),
  KEY `idx_t2_mod_partners_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_rel_partners_contacts_records
CREATE TABLE IF NOT EXISTS `t2_rel_partners_contacts_records` (
  `partner_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`partner_id`,`contact_id`),
  KEY `idx_rel_cont_part` (`contact_id`,`partner_id`),
  CONSTRAINT `fk_rel_pc_contact`
    FOREIGN KEY (`contact_id`) REFERENCES `t2_mod_contacts_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_pc_partner` FOREIGN KEY (`partner_id`)
    REFERENCES `t2_mod_partners_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_mod_partners_records_co_owners
CREATE TABLE IF NOT EXISTS `t2_mod_partners_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_ptn_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_ptn_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_ptn_co_user` (`user_id`,`record_id`),
  KEY `idx_ptn_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_ptn_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_partners_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Drop legacy compatibility views

-- ============================================================================
-- Relational Tag Assignments: t2_mod_partners_tags (record_id <-> tag_id)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t2_mod_partners_tags` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id`  INT UNSIGNED NOT NULL COMMENT 'FK to mod_partners_records.id',
    `tag_id`     INT UNSIGNED NOT NULL COMMENT 'FK to core_tag_value_records.id',
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_partners_tags_record_tag` (`record_id`, `tag_id`),
    KEY `idx_partners_tags_tag_record`       (`tag_id`, `record_id`),
    KEY `idx_partners_tags_record_id`        (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
