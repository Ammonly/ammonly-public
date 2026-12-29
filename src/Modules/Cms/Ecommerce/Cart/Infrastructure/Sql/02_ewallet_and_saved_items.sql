-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Cart - Save for Later, eWallet, Gift Cards & Loyalty Escrow
-- Table prefix: s_
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_saved_cart_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `session_token` varchar(64) NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `item_type` enum('product','service') NOT NULL DEFAULT 'product',
  `product_id` int(10) unsigned DEFAULT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `item_name` varchar(255) NOT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `unit_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `attributes_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attributes_snapshot`)),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_shop_saved_token` (`session_token`, `special_access`),
  KEY `idx_shop_saved_user` (`user_id`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_ewallet_accounts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `available_balance_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `escrow_balance_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `loyalty_points` int(11) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT '',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_ewallet_user` (`user_id`),
  KEY `idx_cms_ewallet_access_user` (`special_access`, `user_id`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_ewallet_ledger_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `entry_type` enum('loyalty_reward','return_bonus','gift_card','redemption') NOT NULL,
  `status` enum('escrow','available','released','redeemed','voided') NOT NULL DEFAULT 'escrow',
  `amount_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `points_delta` int(11) NOT NULL DEFAULT 0,
  `unlocks_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_shop_ewallet_ledger_user` (`user_id`, `status`),
  KEY `idx_shop_ewallet_escrow` (`status`, `unlocks_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_gift_cards_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(64) NOT NULL,
  `initial_amount_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `remaining_amount_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(3) NOT NULL DEFAULT '',
  `expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_gift_card_code` (`code`),
  KEY `idx_cms_gift_card_access_exp` (`special_access`, `expires_at`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
