-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Catalog - Back-in-Stock Alerts & B2B Volume Tier Pricing
-- Table prefix: s_
-- ============================================================================

-- Table: t3_mod_stock_alerts_records (Boolean availability alerts when `is_for_sale` becomes 1)
CREATE TABLE IF NOT EXISTS `t3_mod_stock_alerts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `email` varchar(191) NOT NULL,
  `language_code` varchar(12) NOT NULL DEFAULT 'en',
  `is_notified` tinyint(1) NOT NULL DEFAULT 0,
  `notified_at` datetime(6) DEFAULT NULL,
  `confirmed_at` datetime(6) DEFAULT NULL,
  `confirm_token_hash` varchar(64) DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_stock_alert` (`product_id`,`email`),
  KEY `idx_shop_stock_alert_pending` (`product_id`,`is_notified`,`special_access`),
  KEY `idx_shop_stock_alert_token` (`confirm_token_hash`),
  CONSTRAINT `fk_shop_stock_alert_prod` FOREIGN KEY (`product_id`)
    REFERENCES `t3_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: t3_mod_product_price_tiers_records (B2B wholesale quantity tier pricing)
CREATE TABLE IF NOT EXISTS `t3_mod_product_price_tiers_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned NOT NULL,
  `min_quantity` int(10) unsigned NOT NULL DEFAULT 5,
  `unit_price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `unit_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `discount_percent` decimal(5,2) DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_price_tier_qty` (`product_id`,`min_quantity`),
  KEY `idx_shop_price_tier_prod` (`product_id`,`special_access`,`min_quantity`),
  CONSTRAINT `fk_shop_price_tier_prod` FOREIGN KEY (`product_id`)
    REFERENCES `t3_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
