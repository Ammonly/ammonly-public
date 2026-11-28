-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Coupons - Entities Schema
-- Table prefix: s_
-- ============================================================================

-- Table: s_mod_coupons_records (Discount coupon definitions and rules)
CREATE TABLE IF NOT EXISTS `s_mod_coupons_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `name` varchar(128) NOT NULL,
  `discount_type` enum('percentage','fixed_amount','free_shipping','buy_x_get_y') NOT NULL DEFAULT 'percentage',
  `discount_value` decimal(15,2) NOT NULL DEFAULT 0.00,
  `min_order_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `max_discount_cap` decimal(15,2) DEFAULT NULL,
  `usage_limit_total` int(10) unsigned DEFAULT NULL,
  `usage_limit_per_user` int(10) unsigned NOT NULL DEFAULT 1,
  `used_count` int(10) unsigned NOT NULL DEFAULT 0,
  `exclude_discounted` tinyint(1) NOT NULL DEFAULT 1,
  `conditions_json` longtext DEFAULT NULL,
  `is_auto_apply` tinyint(1) NOT NULL DEFAULT 0,
  `budget_limit_gross` decimal(15,2) DEFAULT NULL,
  `budget_used_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `is_public` tinyint(1) NOT NULL DEFAULT 0,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `valid_from` datetime DEFAULT NULL,
  `valid_to` datetime DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_coupon_code` (`code`),
  KEY `idx_shop_coupon_active` (`is_active`, `is_public`, `valid_from`, `valid_to`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_coupon_usages_records (Audit log of redeemed discount coupons)
CREATE TABLE IF NOT EXISTS `s_mod_coupon_usages_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `coupon_id` int(10) unsigned NOT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `discount_amount_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `customer_email` varchar(191) NOT NULL,
  `used_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_coupon_usage_cust` (`coupon_id`, `customer_id`),
  KEY `idx_coupon_usage_order` (`order_id`),
  CONSTRAINT `fk_shop_coupon_usage_cpn` FOREIGN KEY (`coupon_id`)
    REFERENCES `s_mod_coupons_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
