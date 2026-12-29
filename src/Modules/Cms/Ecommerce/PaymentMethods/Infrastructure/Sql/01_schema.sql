-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/PaymentMethods - Schema & Baseline Seeds (Module 136)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_payment_methods_records` (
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
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned DEFAULT 1,
  `owner` int(10) unsigned DEFAULT 1,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cms_payment_method_code` (`code`),
  KEY `idx_cms_payment_methods_access_sort` (`special_access`, `sort_order`),
  KEY `idx_t3_mod_payment_methods_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t1_mod_payment_methods_records` LIKE `t3_mod_payment_methods_records`;
CREATE TABLE IF NOT EXISTS `t2_mod_payment_methods_records` LIKE `t3_mod_payment_methods_records`;

INSERT INTO `t3_mod_payment_methods_records` (
  `code`, `gateway_driver`, `provider`, `name`, `description`, `allowed_order_types`,
  `surcharge_fee_gross`, `fee_gross`, `min_order_gross`, `max_order_gross`,
  `requires_b2b`, `is_instant`, `bank_iban`, `instructions`,
  `sort_order`, `special_access`, `created_by`, `owner`
) VALUES
  (
    'transfer', 'bank_transfer', 'bank_transfer', 'Bank Wire Transfer',
    'Traditional pro-forma bank wire transfer', 'all',
    0.00, 0.00, 0.00, NULL,
    0, 0, NULL, NULL,
    10, 1, 1, 1
  ),
  (
    'cod', 'cod', 'cod', 'Cash on Delivery (COD)', 'Pay courier upon parcel delivery', 'all',
    0.00, 0.00, 0.00, NULL,
    0, 0, NULL, NULL,
    20, 1, 1, 1
  ),
  (
    'deferred_invoice', 'trade_credit', 'trade_credit', 'B2B Deferred Invoice (Trade Credit)',
    'Corporate trade credit line', 'b2b',
    0.00, 0.00, 0.00, NULL,
    1, 0, NULL, NULL,
    30, 1, 1, 1
  )
ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `allowed_order_types` = VALUES(`allowed_order_types`),
  `updated_at` = current_timestamp();
