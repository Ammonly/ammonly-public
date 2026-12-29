-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/DigitalDeliveries - Entities Schema (Module 140)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_digital_deliveries_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned NOT NULL,
  `digital_name` varchar(255) NOT NULL,
  `license_key` varchar(191) DEFAULT NULL,
  `download_url` varchar(500) DEFAULT NULL,
  `download_count` int(10) unsigned NOT NULL DEFAULT 0,
  `expires_at` datetime DEFAULT NULL,
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_cms_dig_deliv_cust` (`customer_id`, `special_access`),
  KEY `idx_cms_dig_deliv_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_cms_dig_deliv_ord` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
