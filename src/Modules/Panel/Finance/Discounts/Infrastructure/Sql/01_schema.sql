-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Discount - Schema (Part 1)
-- ============================================================================

-- Table: t2_mod_discounts_records
CREATE TABLE IF NOT EXISTS `t2_mod_discounts_records` (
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
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_discount_code` (`discount_code`),
  KEY `idx_discount_active` (`is_active`),
  KEY `idx_discount_owner` (`owner`),
  CONSTRAINT `fk_discount_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views

-- Physical tables for all 4 tiers
CREATE TABLE IF NOT EXISTS `t1_mod_discounts_records` LIKE `t2_mod_discounts_records`;
CREATE TABLE IF NOT EXISTS `t3_mod_discounts_records` LIKE `t2_mod_discounts_records`;

