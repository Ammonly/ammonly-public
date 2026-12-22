-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Tax - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_tax_groups_records
CREATE TABLE IF NOT EXISTS `c_mod_tax_groups_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `group_code` varchar(32) NOT NULL,
  `group_name` varchar(100) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tax_group_code` (`group_code`),
  KEY `idx_tax_group_active` (`is_active`),
  KEY `fk_tax_group_owner` (`owner`),
  CONSTRAINT `fk_tax_group_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_tax_group_items
CREATE TABLE IF NOT EXISTS `c_mod_tax_group_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `tax_group_id` int(10) unsigned NOT NULL,
  `tax_rate_id` int(10) unsigned NOT NULL,
  `sequence_order` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `is_compound` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = Calculated on base + preceding tax',
  PRIMARY KEY (`id`),
  KEY `idx_tax_group_seq` (`tax_group_id`,`sequence_order`),
  KEY `fk_tax_rate_rel` (`tax_rate_id`),
  CONSTRAINT `fk_tax_group_rel`
    FOREIGN KEY (`tax_group_id`) REFERENCES `c_mod_tax_groups_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_tax_rate_rel` FOREIGN KEY (`tax_rate_id`) REFERENCES `c_mod_tax_rates_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_tax_rates_records
CREATE TABLE IF NOT EXISTS `c_mod_tax_rates_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `tax_code` varchar(32) NOT NULL,
  `tax_name` varchar(100) NOT NULL,
  `rate_percent` decimal(8,4) NOT NULL DEFAULT 0.0000,
  `calculation_mode` enum('exclusive','inclusive','margin','wht') NOT NULL DEFAULT 'exclusive',
  `tax_status` enum('standard','zero_rated','exempt','reverse_charge','out_of_scope') NOT NULL DEFAULT 'standard',
  `tax_class` enum('standard','reduced','super_reduced','parking','zero','exempt') NOT NULL DEFAULT 'standard',
  `country_code` char(2) DEFAULT NULL COMMENT 'ISO 3166-1 alpha-2 destination country for OSS rates (NULL = domestic)',
  `legal_exemption_note` varchar(255) DEFAULT NULL,
  `fiscal_code` varchar(32) DEFAULT NULL COMMENT 'Code for JPK_V7, KSeF or OSS reporting',
  `einvoice_rate_code` varchar(16) DEFAULT NULL COMMENT 'Declarative e-Invoice rate code (e.g. FA(3) TStawkaPodatku)',
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tax_rate_code` (`tax_code`),
  KEY `idx_tax_rate_status` (`tax_status`),
  KEY `idx_tax_rate_oss_lookup` (`special_access`,`is_active`,`country_code`,`tax_class`),
  KEY `idx_tax_rate_mode` (`calculation_mode`),
  KEY `idx_tax_rate_active` (`is_active`),
  KEY `idx_tax_rate_owner` (`owner`),
  CONSTRAINT `fk_tax_rate_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  KEY `idx_c_mod_tax_rates_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_tax_rules_records
CREATE TABLE IF NOT EXISTS `c_mod_tax_rules_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `rule_name` varchar(100) NOT NULL,
  `priority` int(10) unsigned NOT NULL DEFAULT 10,
  `customer_type` enum('all','b2b','b2c') NOT NULL DEFAULT 'all',
  `geo_zone` enum('domestic','eu_vat','eu_consumer','export_world') NOT NULL DEFAULT 'domestic',
  `item_type` enum('all','product','service','margin_goods') NOT NULL DEFAULT 'all',
  `target_tax_rate_id` int(10) unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tax_rule_name` (`rule_name`),
  KEY `idx_tax_rule_match` (`geo_zone`,`customer_type`,`item_type`,`priority`),
  KEY `idx_tax_rule_active` (`is_active`),
  KEY `fk_tax_rule_rate` (`target_tax_rate_id`),
  KEY `fk_tax_rule_owner` (`owner`),
  CONSTRAINT `fk_tax_rule_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_tax_rule_rate`
    FOREIGN KEY (`target_tax_rate_id`) REFERENCES `c_mod_tax_rates_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views

-- Physical tables for all 4 tiers
CREATE TABLE IF NOT EXISTS `p_mod_tax_rates_records` LIKE `c_mod_tax_rates_records`;
CREATE TABLE IF NOT EXISTS `h_mod_tax_rates_records` LIKE `c_mod_tax_rates_records`;
CREATE TABLE IF NOT EXISTS `s_mod_tax_rates_records` LIKE `c_mod_tax_rates_records`;
CREATE TABLE IF NOT EXISTS `p_mod_tax_groups_records` LIKE `c_mod_tax_groups_records`;
CREATE TABLE IF NOT EXISTS `h_mod_tax_groups_records` LIKE `c_mod_tax_groups_records`;
CREATE TABLE IF NOT EXISTS `s_mod_tax_groups_records` LIKE `c_mod_tax_groups_records`;
CREATE TABLE IF NOT EXISTS `p_mod_tax_group_items` LIKE `c_mod_tax_group_items`;
CREATE TABLE IF NOT EXISTS `h_mod_tax_group_items` LIKE `c_mod_tax_group_items`;
CREATE TABLE IF NOT EXISTS `s_mod_tax_group_items` LIKE `c_mod_tax_group_items`;
CREATE TABLE IF NOT EXISTS `p_mod_tax_rules_records` LIKE `c_mod_tax_rules_records`;
CREATE TABLE IF NOT EXISTS `h_mod_tax_rules_records` LIKE `c_mod_tax_rules_records`;
CREATE TABLE IF NOT EXISTS `s_mod_tax_rules_records` LIKE `c_mod_tax_rules_records`;



