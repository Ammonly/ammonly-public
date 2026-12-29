-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Wishlist - Entities Schema
-- Table prefix: s_
-- ============================================================================

-- Table: t3_mod_shop_wishlist_records (Storefront customer saved wishlist items)
CREATE TABLE IF NOT EXISTS `t3_mod_shop_wishlist_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `variant_id` int(10) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_wishlist_cust_prod_var` (`customer_id`, `product_id`, `variant_id`),
  KEY `idx_shop_wishlist_customer` (`customer_id`, `special_access`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
