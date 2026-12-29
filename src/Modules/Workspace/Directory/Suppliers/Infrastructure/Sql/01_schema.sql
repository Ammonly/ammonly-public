-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Suppliers - Schema
-- ============================================================================

-- Table: t2_mod_suppliers_records
CREATE TABLE IF NOT EXISTS `t2_mod_suppliers_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL COMMENT 'Supplier / Vendor / Brand name',
  `short_name` varchar(128) DEFAULT NULL COMMENT 'Short brand name',
  `slug` varchar(128) NOT NULL COMMENT 'Unique URL slug for storefront',
  `logo_url` varchar(255) DEFAULT NULL COMMENT 'Supplier / Brand logo image URL',
  `tax_identifier` varchar(64) DEFAULT NULL COMMENT 'Tax identification number (NIP/VAT ID)',
  `tax_identifier_kind` varchar(24) NOT NULL DEFAULT 'nip' COMMENT 'nip, eu_vat, other, internal_id, none',
  `eori_number` varchar(32) DEFAULT NULL COMMENT 'FA(3) NrEORI customs identifier',
  `is_related_party_tp` tinyint(1) unsigned NOT NULL DEFAULT 0 COMMENT 'FA(3) TP related-party marker',
  `default_bank_account_id` int(10) unsigned DEFAULT NULL COMMENT 'Default payout bank account in #110',
  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Supplier status (active, inactive)',
  `website` varchar(255) DEFAULT NULL COMMENT 'Official website URL',
  `email` varchar(128) DEFAULT NULL COMMENT 'Contact email address',
  `phone` varchar(64) DEFAULT NULL COMMENT 'Contact phone number',
  `postal_address` varchar(512) DEFAULT NULL COMMENT 'GPSR manufacturer registered postal address',
  `country_code` varchar(2) DEFAULT NULL COMMENT 'GPSR manufacturer ISO-3166-1 alpha-2 country code',
  `eu_responsible_name` varchar(255) DEFAULT NULL COMMENT 'GPSR EU Responsible Person legal name',
  `eu_responsible_address` varchar(512) DEFAULT NULL COMMENT 'GPSR EU Responsible Person postal address',
  `eu_responsible_email` varchar(191) DEFAULT NULL COMMENT 'GPSR EU Responsible Person electronic contact',
  `safety_info` text DEFAULT NULL COMMENT 'GPSR general safety instructions and compliance notes',
  `description` text DEFAULT NULL COMMENT 'Brand / supplier overview and description',
  `is_public` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Show brand in storefront',
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Display ordering in storefront',
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Pinned record flag',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) COMMENT 'Creation timestamp',
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'User ID who created the record',
  `owner` int(10) unsigned NOT NULL DEFAULT 1 COMMENT 'User ID of the record owner',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_suppliers_slug` (`slug`),
  KEY `idx_suppliers_name` (`name`),
  KEY `idx_suppliers_tax_id` (`tax_identifier`),
  KEY `idx_suppliers_status` (`status`),
  KEY `idx_suppliers_public` (`is_public`,`sort_order`),
  KEY `idx_suppliers_owner` (`owner`),
  KEY `idx_suppliers_created_at` (`created_at`),
  KEY `idx_t2_mod_suppliers_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cleanup legacy views
