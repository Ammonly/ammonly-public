-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Cart - Corporate B2B Shareable Carts, Approvals & Price Lists
-- Table prefix: s_
-- ============================================================================

CREATE TABLE IF NOT EXISTS `s_mod_shared_carts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `selector` char(16) NOT NULL,
  `verifier_hash` char(64) NOT NULL,
  `created_by_user_id` int(10) unsigned DEFAULT NULL,
  `crm_cart_id` int(10) unsigned DEFAULT NULL,
  `is_price_locked` tinyint(1) NOT NULL DEFAULT 0,
  `currency` varchar(3) NOT NULL DEFAULT 'PLN',
  `items_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`items_json`)),
  `expires_at` datetime NOT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_shared_cart_sel` (`selector`),
  KEY `idx_shop_shared_cart_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_b2b_cart_approvals_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `requester_user_id` int(10) unsigned NOT NULL,
  `company_id` int(10) unsigned NOT NULL,
  `approver_user_id` int(10) unsigned DEFAULT NULL,
  `status` enum('pending','approved','rejected','consumed') NOT NULL DEFAULT 'pending',
  `total_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(3) NOT NULL DEFAULT 'PLN',
  `items_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`items_json`)),
  `note` varchar(500) DEFAULT NULL,
  `decided_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_shop_b2b_appr_comp` (`company_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_b2b_contract_prices_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `unit_price_net` decimal(15,2) DEFAULT NULL,
  `discount_percent` decimal(5,2) DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'PLN',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_shop_b2b_cp_lookup` (`company_id`, `product_id`, `category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
