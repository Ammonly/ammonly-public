-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Contacts - Schema (Part 1)
-- ============================================================================

-- Table: t2_mod_contacts_records
CREATE TABLE IF NOT EXISTS `t2_mod_contacts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `c_name` varchar(255) DEFAULT NULL COMMENT 'CardDAV UID (RFC 6350)',
  `c_etag` varchar(64) DEFAULT NULL COMMENT 'CardDAV ETag version',
  `first_name` varchar(100) NOT NULL DEFAULT '' COMMENT 'First name',
  `last_name` varchar(100) NOT NULL DEFAULT '' COMMENT 'Last name',
  `formatted_name` varchar(255) DEFAULT NULL COMMENT 'vCard FN (Formatted Name)',
  `c_o` varchar(255) DEFAULT NULL COMMENT 'Primary organization / company (vCard ORG)',
  `organizations` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: companies, partners',
  `gender` varchar(32) DEFAULT NULL COMMENT 'Gender picklist (female, male, other)',
  `job_title` varchar(128) DEFAULT NULL COMMENT 'Job position / title',
  `tags` text DEFAULT NULL COMMENT 'JSON array of assigned user tags',
  `email` varchar(191) DEFAULT NULL COMMENT 'Primary email address',
  `secondary_email` varchar(128) DEFAULT NULL COMMENT 'Secondary email address',
  `phone` varchar(64) DEFAULT NULL COMMENT 'Work phone number (TEL;TYPE=WORK)',
  `secondary_phone` varchar(64) DEFAULT NULL COMMENT 'Home phone number (TEL;TYPE=HOME)',
  `website` varchar(255) DEFAULT NULL COMMENT 'Website URL',
  `birthday` date DEFAULT NULL COMMENT 'Birthday date (vCard BDAY)',
  `address_street` varchar(255) DEFAULT NULL COMMENT 'Street name',
  `address_building_number` varchar(32) DEFAULT NULL COMMENT 'Building number',
  `address_apartment_number` varchar(32) DEFAULT NULL COMMENT 'Apartment / suite number',
  `address_postal_code` varchar(32) DEFAULT NULL COMMENT 'Postal / zip code',
  `address_city` varchar(128) DEFAULT NULL COMMENT 'City',
  `address_country` varchar(64) DEFAULT NULL COMMENT 'Country',
  `address_latitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical latitude (WGS-84)',
  `address_longitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical longitude (WGS-84)',
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'Hierarchical parent contact ID',
  `locale` varchar(12) NOT NULL DEFAULT 'pl' COMMENT 'Language locale (pl, en)',
  `description` text DEFAULT NULL COMMENT 'Notes and description',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Pinned record flag',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) COMMENT 'Creation timestamp',
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6) COMMENT 'Last update',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'User ID who created the record',
  `owner` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'User ID of the record owner',
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'JSON array of external shared emails' CHECK (json_valid(`shared_with`)),
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_contacts_c_name` (`c_name`),
  KEY `idx_contacts_name` (`last_name`,`first_name`),
  KEY `idx_contacts_parent` (`parent_id`),
  UNIQUE KEY `uk_contacts_email` (`email`),
  KEY `idx_contacts_phone` (`phone`),
  KEY `idx_contacts_pinned` (`is_pinned`,`id`),
  KEY `idx_contacts_owner` (`owner`),
  KEY `idx_contacts_created_at` (`created_at`),
  KEY `idx_contacts_coordinates` (`address_latitude`,`address_longitude`),
  KEY `idx_contacts_organizations` (`organizations`),
  KEY `idx_t2_mod_contacts_records_shared` (`is_shared`),
  KEY `idx_contacts_access_id` (`special_access`,`id`),
  KEY `idx_contacts_access_name` (`special_access`,`last_name`,`first_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop t2_mod_contacts_records

-- Table: t2_mod_contacts_records_co_owners
CREATE TABLE IF NOT EXISTS `t2_mod_contacts_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cnt_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_cnt_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_cnt_co_user` (`user_id`,`record_id`),
  KEY `idx_cnt_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_cnt_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_contacts_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_mod_contacts_records_relations
CREATE TABLE IF NOT EXISTS `t2_mod_contacts_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_t2_cnt_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_t2_cnt_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_t2_cnt_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_contacts_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views

-- ============================================================================
-- Relational Tag Assignments: t2_mod_contacts_tags (record_id <-> tag_id)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t2_mod_contacts_tags` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id`  INT UNSIGNED NOT NULL COMMENT 'FK to mod_contacts_records.id',
    `tag_id`     INT UNSIGNED NOT NULL COMMENT 'FK to core_tag_value_records.id',
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_contacts_tags_record_tag` (`record_id`, `tag_id`),
    KEY `idx_contacts_tags_tag_record`       (`tag_id`, `record_id`),
    KEY `idx_contacts_tags_record_id`        (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
