-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Companies - Schema (Part 1)
-- ============================================================================

-- Table: t2_mod_companies_records
CREATE TABLE IF NOT EXISTS `t2_mod_companies_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL COMMENT 'Company name',
  `short_name` varchar(128) DEFAULT NULL COMMENT 'Company short name',
  `logo_url` varchar(255) DEFAULT NULL COMMENT 'Company logo image URL',
  `tax_identifier` varchar(64) DEFAULT NULL COMMENT 'Tax identification number (NIP/KRS/VAT ID)',
  `tax_identifier_kind` varchar(24) NOT NULL DEFAULT 'nip' COMMENT 'nip, eu_vat, other, internal_id, none',
  `eori_number` varchar(32) DEFAULT NULL COMMENT 'FA(3) NrEORI customs identifier',
  `gln_number` varchar(32) DEFAULT NULL COMMENT 'FA(3) GS1 GLN location identifier',
  `customer_code` varchar(64) DEFAULT NULL COMMENT 'FA(3) NrKlienta customer code',
  `jst_flag` tinyint(1) unsigned NOT NULL DEFAULT 2 COMMENT 'FA(3) JST subordinate unit: 1=Yes, 2=No',
  `vat_group_gv_flag` tinyint(1) unsigned NOT NULL DEFAULT 2 COMMENT 'FA(3) VAT Group member: 1=Yes, 2=No',
  `is_related_party_tp` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT 'FA(3) TP related-party marker',
  `default_bank_account_id` int(10) unsigned DEFAULT NULL COMMENT 'Default bank account in #110',
  `status` varchar(32) NOT NULL DEFAULT 'lead' COMMENT 'Company status picklist (lead, active, lost, inactive)',
  `categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'JSON array of selected product and service category paths' CHECK (json_valid(`categories`)),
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
  `address_latitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical latitude (WGS-84)',
  `address_longitude` decimal(10,7) DEFAULT NULL COMMENT 'Geographical longitude (WGS-84)',
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'Parent company or parent corporation record ID',
  `locale` varchar(12) NOT NULL DEFAULT 'pl' COMMENT 'Language locale (pl, en)',
  `description` text DEFAULT NULL COMMENT 'Notes and description',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Pinned record flag',
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT '1=Shared across tiers, 0=CRM only',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) COMMENT 'Creation timestamp',
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6) COMMENT 'Last update',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'User ID who created the record',
  `owner` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'User ID of the record owner',
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    COMMENT 'JSON array of external shared emails' CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_companies_name` (`name`),
  KEY `idx_companies_parent` (`parent_id`),
  KEY `idx_companies_tax_id` (`tax_identifier`),
  KEY `idx_companies_status` (`status`),
  KEY `idx_companies_email` (`email`),
  KEY `idx_companies_phone` (`phone`),
  KEY `idx_companies_pinned` (`is_pinned`,`id`),
  KEY `idx_companies_owner` (`owner`),
  KEY `idx_companies_created_at` (`created_at`),
  KEY `idx_companies_coordinates` (`address_latitude`,`address_longitude`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_rel_companies_contacts_records
CREATE TABLE IF NOT EXISTS `t2_rel_companies_contacts_records` (
  `company_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`company_id`,`contact_id`),
  KEY `idx_rel_cont_comp` (`contact_id`,`company_id`),
  CONSTRAINT `fk_rel_cc_company`
    FOREIGN KEY (`company_id`) REFERENCES `t2_mod_companies_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_cc_contact`
    FOREIGN KEY (`contact_id`) REFERENCES `t2_mod_contacts_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t2_mod_companies_records_co_owners
CREATE TABLE IF NOT EXISTS `t2_mod_companies_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cmp_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_cmp_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_cmp_co_user` (`user_id`,`record_id`),
  KEY `idx_cmp_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_cmp_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_companies_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Drop legacy compatibility views

-- ============================================================================
-- Relational Tag Assignments: t2_mod_companies_tags (record_id <-> tag_id)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t2_mod_companies_tags` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id`  INT UNSIGNED NOT NULL COMMENT 'FK to mod_companies_records.id',
    `tag_id`     INT UNSIGNED NOT NULL COMMENT 'FK to core_tag_value_records.id',
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_companies_tags_record_tag` (`record_id`, `tag_id`),
    KEY `idx_companies_tags_tag_record`       (`tag_id`, `record_id`),
    KEY `idx_companies_tags_record_id`        (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
