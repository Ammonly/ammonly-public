-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Catalog - Suppliers & Brands Schema
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_suppliers_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `slug` varchar(128) NOT NULL,
  `logo_url` varchar(255) DEFAULT NULL,
  `website` varchar(255) DEFAULT NULL,
  `email` varchar(128) DEFAULT NULL,
  `postal_address` varchar(512) DEFAULT NULL,
  `country_code` varchar(2) DEFAULT NULL,
  `eu_responsible_name` varchar(255) DEFAULT NULL,
  `eu_responsible_address` varchar(512) DEFAULT NULL,
  `eu_responsible_email` varchar(191) DEFAULT NULL,
  `safety_info` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `is_public` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_suppliers_slug` (`slug`),
  KEY `idx_cms_suppliers_public` (`is_public`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
