-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Reviews - Entities Schema
-- Table prefix: s_
-- ============================================================================

-- Table: s_mod_reviews_records (Customer product reviews and star ratings)
CREATE TABLE IF NOT EXISTS `s_mod_reviews_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `product_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `crm_review_id` int(10) unsigned DEFAULT NULL,
  `author_name` varchar(128) NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL DEFAULT 5,
  `title` varchar(255) DEFAULT NULL,
  `headline` varchar(255) DEFAULT NULL,
  `content` text NOT NULL,
  `pros` varchar(255) DEFAULT NULL,
  `cons` varchar(255) DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'pending',
  `seller_reply` text DEFAULT NULL,
  `seller_reply_at` datetime(6) DEFAULT NULL,
  `verified_purchase` tinyint(1) NOT NULL DEFAULT 1,
  `is_approved` tinyint(1) NOT NULL DEFAULT 0,
  `is_verified_buyer` tinyint(1) NOT NULL DEFAULT 1,
  `special_access` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_shop_review_prod_cust` (`product_id`, `customer_id`),
  KEY `idx_shop_review_crm` (`crm_review_id`),
  KEY `idx_shop_review_prod` (`product_id`),
  KEY `idx_shop_review_serv` (`service_id`),
  KEY `idx_shop_review_cust` (`customer_id`),
  KEY `idx_shop_review_status` (`status`),
  KEY `idx_shop_review_appr` (`is_approved`),
  CONSTRAINT `fk_shop_review_prod` FOREIGN KEY (`product_id`)
    REFERENCES `s_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
