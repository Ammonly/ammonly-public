-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Structure - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_structure_records
CREATE TABLE IF NOT EXISTS `c_mod_structure_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(128) NOT NULL,
  `code` varchar(32) DEFAULT NULL,
  `domains` text DEFAULT NULL COMMENT 'Comma or newline-separated internal organization domains',
  `parent_id` int(10) unsigned DEFAULT NULL,
  `structure_type` varchar(64) NOT NULL DEFAULT 'department',
  `discount_mode` enum('item','global','none') NOT NULL DEFAULT 'item',
  `tax_mode` enum('exclusive','inclusive','margin','none') NOT NULL DEFAULT 'exclusive',
  `description` text DEFAULT NULL,
  `logo` varchar(255) DEFAULT NULL,
  `address_street` varchar(255) DEFAULT NULL,
  `address_building_number` varchar(32) DEFAULT NULL,
  `address_apartment_number` varchar(32) DEFAULT NULL,
  `address_postal_code` varchar(32) DEFAULT NULL,
  `address_city` varchar(128) DEFAULT NULL,
  `address_country` varchar(64) DEFAULT NULL,
  `address_latitude` decimal(10,7) DEFAULT NULL,
  `address_longitude` decimal(10,7) DEFAULT NULL,
  `tax_identifier` varchar(32) DEFAULT NULL COMMENT 'NIP or Tax Identification Number',
  `full_legal_name` varchar(255) DEFAULT NULL COMMENT 'FA(3) Stopka/Rejestry PelnaNazwa',
  `eu_vat_prefix` varchar(4) DEFAULT NULL COMMENT 'FA(3) Podmiot1 PrefiksPodatnika (e.g. PL)',
  `eori_number` varchar(32) DEFAULT NULL COMMENT 'FA(3) Podmiot1 NrEORI',
  `ksef_internal_id` varchar(20) DEFAULT NULL COMMENT 'FA(3) Podmiot3 IDWew (NIP-XXXXX)',
  `taxpayer_status_code` tinyint(1) unsigned DEFAULT NULL COMMENT 'FA(3) StatusInfoPodatnika 1..4',
  `krs_number` varchar(32) DEFAULT NULL,
  `regon_number` varchar(32) DEFAULT NULL,
  `bdo_number` varchar(32) DEFAULT NULL,
  `default_issue_place` varchar(128) DEFAULT NULL,
  `default_bank_account_id` int(10) unsigned DEFAULT NULL COMMENT 'Default settlement account in #110',
  `invoice_bank_accounts_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`invoice_bank_accounts_json`)),
  `jst_flag` tinyint(1) unsigned NOT NULL DEFAULT 2 COMMENT 'FA(3) JST flag: 1=Yes, 2=No',
  `vat_group_gv_flag` tinyint(1) unsigned NOT NULL DEFAULT 2 COMMENT 'FA(3) GV flag: 1=Yes, 2=No',
  `email` varchar(128) DEFAULT NULL,
  `phone` varchar(64) DEFAULT NULL,
  `website` varchar(128) DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `is_storefront_default` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL,
  `owner` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `shared_with` JSON DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_admin_struct_parent` (`parent_id`),
  KEY `idx_admin_struct_status` (`special_access`,`status`),
  KEY `idx_admin_struct_storefront_default` (`is_storefront_default`,`special_access`,`status`),
  KEY `idx_admin_struct_sort` (`sort_order`),
  KEY `idx_c_mod_structure_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cleanup legacy compatibility views

-- Table: c_rel_users_structure
CREATE TABLE IF NOT EXISTS `c_rel_users_structure` (
    `user_id`      INT UNSIGNED NOT NULL,
    `structure_id` INT UNSIGNED NOT NULL,
    `created_at`   DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`user_id`, `structure_id`),
    INDEX `idx_c_structure` (`structure_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_structure_records_co_owners
CREATE TABLE IF NOT EXISTS `c_mod_structure_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_str_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_str_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_str_co_user` (`user_id`,`record_id`),
  KEY `idx_str_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_str_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_structure_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cleanup legacy cross-tier views before creating isolated per-tier physical tables
DROP VIEW IF EXISTS `p_mod_structure_records`;
DROP VIEW IF EXISTS `h_mod_structure_records`;
DROP VIEW IF EXISTS `s_mod_structure_records`;
DROP VIEW IF EXISTS `p_rel_users_structure`;
DROP VIEW IF EXISTS `h_rel_users_structure`;
DROP VIEW IF EXISTS `s_rel_users_structure`;
DROP VIEW IF EXISTS `p_mod_structure_records_co_owners`;
DROP VIEW IF EXISTS `h_mod_structure_records_co_owners`;
DROP VIEW IF EXISTS `s_mod_structure_records_co_owners`;

-- Per-tier organizational structure tables (Panel, Helpdesk, Shop)
CREATE TABLE IF NOT EXISTS `p_mod_structure_records` LIKE `c_mod_structure_records`;
CREATE TABLE IF NOT EXISTS `h_mod_structure_records` LIKE `c_mod_structure_records`;
CREATE TABLE IF NOT EXISTS `s_mod_structure_records` LIKE `c_mod_structure_records`;

-- Per-tier user-to-structure M:M relation tables
CREATE TABLE IF NOT EXISTS `p_rel_users_structure` LIKE `c_rel_users_structure`;
CREATE TABLE IF NOT EXISTS `h_rel_users_structure` LIKE `c_rel_users_structure`;
CREATE TABLE IF NOT EXISTS `s_rel_users_structure` LIKE `c_rel_users_structure`;

-- Per-tier structure co-owners tables
CREATE TABLE IF NOT EXISTS `p_mod_structure_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_p_str_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_p_str_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_p_str_co_user` (`user_id`,`record_id`),
  KEY `idx_p_str_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_p_str_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `p_mod_structure_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_structure_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_str_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_h_str_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_h_str_co_user` (`user_id`,`record_id`),
  KEY `idx_h_str_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_h_str_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `h_mod_structure_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_structure_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_s_str_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_s_str_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_s_str_co_user` (`user_id`,`record_id`),
  KEY `idx_s_str_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_s_str_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `s_mod_structure_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

