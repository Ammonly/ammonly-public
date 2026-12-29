-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/ShippingMethods - Schema & Baseline Seeds (Module 135)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_shipping_methods_records` (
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
  `tax_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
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
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned DEFAULT 1,
  `owner` int(10) unsigned DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cms_shipping_method_code` (`code`),
  KEY `idx_cms_shipping_methods_access_sort` (`special_access`, `sort_order`),
  KEY `idx_t3_mod_shipping_methods_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t1_mod_shipping_methods_records` LIKE `t3_mod_shipping_methods_records`;
CREATE TABLE IF NOT EXISTS `t2_mod_shipping_methods_records` LIKE `t3_mod_shipping_methods_records`;

INSERT INTO `t3_mod_shipping_methods_records` (
  `code`, `carrier_code`, `carrier_name`, `name`, `description`, `delivery_type`,
  `allowed_countries_json`, `price_net`, `base_price_gross`, `price_gross`, `tax_rate`,
  `free_from_gross`, `cabinet_prices_json`, `max_weight_kg`,
  `free_shipping_eligible`, `requires_locker`, `lead_time_label`, `lead_time_days`, `estimated_days`,
  `tracking_url_template`, `sort_order`, `special_access`, `created_by`, `owner`
) VALUES
  (
    'courier', 'courier', 'Courier Service', 'Standard Courier', 'Door-to-door tracked courier delivery', 'courier',
    NULL, 0.00, 0.00, 0.00, 0.00,
    NULL, NULL, NULL,
    1, 0, '1-2 business days', 2, 2,
    NULL, 10, 1, 1, 1
  ),
  (
    'parcel_locker', 'parcel_locker', 'Parcel Locker Network', 'Parcel Locker 24/7',
    'Automated parcel locker pickup 24/7', 'locker',
    NULL, 0.00, 0.00, 0.00, 0.00,
    NULL, NULL, 25.000,
    1, 1, '1-2 business days', 2, 2,
    NULL, 20, 1, 1, 1
  ),
  (
    'express', 'express', 'Express Courier', 'Express Priority Courier',
    'Priority next business day courier dispatch', 'express',
    NULL, 0.00, 0.00, 0.00, 0.00,
    NULL, NULL, NULL,
    0, 0, 'Next business day', 1, 1,
    NULL, 30, 1, 1, 1
  ),
  (
    'electronic', 'electronic', 'Digital Fulfillment', 'Electronic Delivery',
    'Instant digital license or scheduled service', 'electronic',
    NULL, 0.00, 0.00, 0.00, 0.00,
    NULL, NULL, NULL,
    1, 0, 'Instant', 0, 0,
    NULL, 40, 1, 1, 1
  )
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `delivery_type` = VALUES(`delivery_type`),
  `updated_at` = current_timestamp();
