-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Ammonly Shop Checkout: Declarative Shipping & Payment Methods (`D1 = Option A`)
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

CREATE TABLE IF NOT EXISTS `s_mod_payment_methods_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) NOT NULL,
  `gateway_driver` varchar(64) NOT NULL DEFAULT 'manual',
  `provider` varchar(64) NOT NULL DEFAULT 'manual',
  `name` varchar(128) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `allowed_order_types` varchar(16) NOT NULL DEFAULT 'all',
  `surcharge_fee_gross` decimal(12,2) NOT NULL DEFAULT 0.00,
  `fee_gross` decimal(12,2) NOT NULL DEFAULT 0.00,
  `min_order_gross` decimal(12,2) NOT NULL DEFAULT 0.00,
  `max_order_gross` decimal(12,2) DEFAULT NULL,
  `requires_b2b` tinyint(1) NOT NULL DEFAULT 0,
  `is_instant` tinyint(1) NOT NULL DEFAULT 0,
  `bank_iban` varchar(64) DEFAULT NULL,
  `instructions` text DEFAULT NULL,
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
  UNIQUE KEY `uq_shop_payment_method_code` (`code`),
  KEY `idx_shop_payment_methods_active_sort` (`special_access`, `is_active`, `sort_order`),
  KEY `idx_s_mod_payment_methods_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `s_mod_shipping_methods_records` (
  `code`, `carrier_code`, `carrier_name`, `name`, `description`, `delivery_type`,
  `allowed_countries_json`, `price_net`, `base_price_gross`, `price_gross`, `tax_rate`,
  `free_from_gross`, `cabinet_prices_json`, `max_weight_kg`,
  `free_shipping_eligible`, `requires_locker`, `lead_time_label`, `lead_time_days`, `estimated_days`,
  `tracking_url_template`, `sort_order`, `is_active`, `special_access`, `created_by`, `owner`
) VALUES
  (
    'courier', 'courier', 'Courier Service', 'Standard Courier', 'Door-to-door tracked courier delivery', 'courier',
    NULL, 15.44, 18.99, 18.99, 23.00,
    250.00, NULL, NULL,
    1, 0, '1-2 business days', 2, 2,
    NULL, 10, 1, 1, 1, 1
  ),
  (
    'paczkomat', 'parcel_locker', 'Parcel Locker Network', 'Parcel Locker 24/7',
    'Automated parcel locker pickup 24/7', 'locker',
    '["PL"]', 12.19, 14.99, 14.99, 23.00,
    250.00, '{"A":13.99,"B":14.99,"C":16.99}', 25.000,
    1, 1, '1-2 business days', 2, 2,
    NULL, 20, 1, 1, 1, 1
  ),
  (
    'express', 'express', 'Express Courier', 'Express Priority Courier',
    'Priority next business day courier dispatch', 'express',
    NULL, 20.32, 24.99, 24.99, 23.00,
    NULL, NULL, NULL,
    0, 0, 'Next business day', 1, 1,
    NULL, 30, 1, 1, 1, 1
  ),
  (
    'electronic', 'electronic', 'Digital Fulfillment', 'Electronic Delivery',
    'Instant digital license or scheduled service', 'electronic',
    NULL, 0.00, 0.00, 0.00, 23.00,
    0.00, NULL, NULL,
    1, 0, 'Instant', 0, 0,
    NULL, 40, 1, 1, 1, 1
  )
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `delivery_type` = VALUES(`delivery_type`),
  `updated_at` = current_timestamp();

INSERT INTO `s_mod_payment_methods_records` (
  `code`, `gateway_driver`, `provider`, `name`, `description`, `allowed_order_types`,
  `surcharge_fee_gross`, `fee_gross`, `min_order_gross`, `max_order_gross`,
  `requires_b2b`, `is_instant`, `bank_iban`, `instructions`,
  `sort_order`, `is_active`, `special_access`, `created_by`, `owner`
) VALUES
  (
    'paynow', 'paynow', 'paynow', 'Instant Online Payment (PayNow)', 'Fast online bank transfer, card & wallet', 'all',
    0.00, 0.00, 0.00, NULL,
    0, 1, NULL, NULL,
    10, 1, 1, 1, 1
  ),
  (
    'blik', 'blik', 'blik', 'BLIK Instant Code', 'Instant 6-digit mobile banking authorization', 'all',
    0.00, 0.00, 0.00, NULL,
    0, 1, NULL, NULL,
    20, 1, 1, 1, 1
  ),
  (
    'transfer', 'bank_transfer', 'bank_transfer', 'Bank Wire Transfer',
    'Traditional pro-forma bank wire transfer', 'all',
    0.00, 0.00, 0.00, NULL,
    0, 0, NULL, NULL,
    30, 1, 1, 1, 1
  ),
  (
    'cod', 'cod', 'cod', 'Cash on Delivery (COD)', 'Pay courier upon parcel delivery', 'all',
    5.00, 5.00, 0.00, 1000.00,
    0, 0, NULL, NULL,
    40, 1, 1, 1, 1
  ),
  (
    'deferred_invoice', 'trade_credit', 'trade_credit', 'B2B Deferred Invoice (Trade Credit)',
    'Corporate trade credit line', 'b2b',
    0.00, 0.00, 0.00, NULL,
    1, 0, NULL, NULL,
    50, 1, 1, 1, 1
  )
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `allowed_order_types` = VALUES(`allowed_order_types`),
  `updated_at` = current_timestamp();
