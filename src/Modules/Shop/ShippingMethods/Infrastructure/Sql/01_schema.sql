-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/ShippingMethods - Schema (Module 135)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `s_mod_shipping_methods_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) NOT NULL,
  `carrier_code` varchar(64) NOT NULL DEFAULT 'courier',
  `carrier_name` varchar(128) DEFAULT NULL,
  `name` varchar(128) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `delivery_type` varchar(32) NOT NULL DEFAULT 'courier',
  `allowed_countries_json` longtext DEFAULT NULL CHECK (json_valid(`allowed_countries_json`)),
  `price_net` decimal(12,2) NOT NULL DEFAULT 0.00,
  `base_price_gross` decimal(12,2) NOT NULL DEFAULT 0.00,
  `price_gross` decimal(12,2) NOT NULL DEFAULT 0.00,
  `tax_rate` decimal(5,2) NOT NULL DEFAULT 23.00,
  `free_from_gross` decimal(12,2) DEFAULT NULL,
  `cabinet_prices_json` longtext DEFAULT NULL CHECK (json_valid(`cabinet_prices_json`)),
  `max_weight_kg` decimal(10,3) DEFAULT NULL,
  `free_shipping_eligible` tinyint(1) NOT NULL DEFAULT 1,
  `requires_locker` tinyint(1) NOT NULL DEFAULT 0,
  `lead_time_label` varchar(64) DEFAULT NULL,
  `lead_time_days` int(10) unsigned NOT NULL DEFAULT 2,
  `estimated_days` int(10) unsigned NOT NULL DEFAULT 2,
  `tracking_url_template` varchar(512) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 10,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned DEFAULT 1,
  `owner` int(10) unsigned DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shop_shipping_method_code` (`code`),
  KEY `idx_shop_shipping_methods_active_sort` (`special_access`, `is_active`, `sort_order`),
  KEY `idx_s_mod_shipping_methods_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `p_mod_shipping_methods_records` LIKE `s_mod_shipping_methods_records`;
CREATE TABLE IF NOT EXISTS `h_mod_shipping_methods_records` LIKE `s_mod_shipping_methods_records`;
CREATE TABLE IF NOT EXISTS `c_mod_shipping_methods_records` LIKE `s_mod_shipping_methods_records`;
