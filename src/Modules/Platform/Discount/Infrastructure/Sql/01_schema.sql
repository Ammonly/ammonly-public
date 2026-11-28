-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Discount - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_discounts_records
CREATE TABLE IF NOT EXISTS `c_mod_discounts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `discount_code` varchar(32) NOT NULL,
  `discount_name` varchar(100) NOT NULL,
  `discount_type` enum('percent','amount') NOT NULL DEFAULT 'percent',
  `discount_value` decimal(25,5) NOT NULL DEFAULT 0.00000,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_discount_code` (`discount_code`),
  KEY `idx_discount_active` (`is_active`),
  KEY `idx_discount_owner` (`owner`),
  CONSTRAINT `fk_discount_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views

-- Physical tables for all 4 tiers
CREATE TABLE IF NOT EXISTS `p_mod_discounts_records` LIKE `c_mod_discounts_records`;
CREATE TABLE IF NOT EXISTS `h_mod_discounts_records` LIKE `c_mod_discounts_records`;
CREATE TABLE IF NOT EXISTS `s_mod_discounts_records` LIKE `c_mod_discounts_records`;

