-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/PaymentMethods - Schema (Module 136)
-- ============================================================================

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

CREATE TABLE IF NOT EXISTS `p_mod_payment_methods_records` LIKE `s_mod_payment_methods_records`;
CREATE TABLE IF NOT EXISTS `h_mod_payment_methods_records` LIKE `s_mod_payment_methods_records`;
CREATE TABLE IF NOT EXISTS `c_mod_payment_methods_records` LIKE `s_mod_payment_methods_records`;
