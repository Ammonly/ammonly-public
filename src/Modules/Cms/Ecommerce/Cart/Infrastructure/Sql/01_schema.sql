-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Cart - Entities Schema (Module 124)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_cart_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `session_token` varchar(64) NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `customer_email` varchar(191) DEFAULT NULL,
  `customer_first_name` varchar(100) DEFAULT NULL,
  `customer_last_name` varchar(100) DEFAULT NULL,
  `coupon_code` varchar(64) DEFAULT NULL,
  `cart_status` varchar(40) NOT NULL DEFAULT 'active',
  `currency` varchar(3) NOT NULL DEFAULT '',
  `items_count` int(10) unsigned NOT NULL DEFAULT 0,
  `total_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `recovery_token` varchar(64) DEFAULT NULL,
  `recovery_sent_at` datetime DEFAULT NULL,
  `is_recovered` tinyint(1) NOT NULL DEFAULT 0,
  `last_activity_at` datetime DEFAULT NULL,
  `expires_at` datetime NOT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_cart_token` (`session_token`),
  KEY `idx_cms_cart_user` (`user_id`),
  KEY `idx_cms_cart_contact` (`contact_id`),
  KEY `idx_cms_cart_status` (`cart_status`, `last_activity_at`),
  KEY `idx_cms_cart_recovery` (`recovery_sent_at`, `updated_at`),
  KEY `idx_cms_cart_expires` (`expires_at`),
  CONSTRAINT `fk_cms_cart_user` FOREIGN KEY (`user_id`)
    REFERENCES `t3_mod_users_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_cart_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `cart_id` int(10) unsigned NOT NULL,
  `item_type` enum('product','service') NOT NULL DEFAULT 'product',
  `product_id` int(10) unsigned DEFAULT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `item_name` varchar(255) NOT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `unit_price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `unit_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `tax_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `total_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `attributes_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attributes_snapshot`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_cms_cart_item_cart` (`cart_id`),
  KEY `idx_cms_cart_item_prod` (`product_id`),
  KEY `idx_cms_cart_item_var` (`variant_id`),
  CONSTRAINT `fk_cms_item_cart` FOREIGN KEY (`cart_id`)
    REFERENCES `t3_mod_cart_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cms_item_prod` FOREIGN KEY (`product_id`)
    REFERENCES `t3_mod_products_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cms_item_var` FOREIGN KEY (`variant_id`)
    REFERENCES `t3_mod_product_variants_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
