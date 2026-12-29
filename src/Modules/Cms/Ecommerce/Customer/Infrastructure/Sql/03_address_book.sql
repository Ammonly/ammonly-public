-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Customer - Saved Shipping & Billing Address Book
-- Table prefix: s_
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_customer_addresses_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `label` varchar(64) NOT NULL DEFAULT 'Default',
  `address_type` enum('shipping','billing') NOT NULL DEFAULT 'shipping',
  `first_name` varchar(64) NOT NULL,
  `last_name` varchar(64) NOT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `company_name` varchar(255) DEFAULT NULL,
  `vat_id` varchar(32) DEFAULT NULL,
  `street` varchar(128) NOT NULL,
  `building_number` varchar(32) DEFAULT NULL,
  `postal_code` varchar(16) NOT NULL,
  `city` varchar(64) NOT NULL,
  `country_code` varchar(2) NOT NULL DEFAULT '',
  `locker_code` varchar(16) DEFAULT NULL,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_shop_cust_addr_user` (`user_id`, `special_access`, `is_default`),
  KEY `idx_cms_cust_addr_access_user` (`special_access`, `user_id`, `is_default`, `created_at`),
  CONSTRAINT `fk_shop_cust_addr_user` FOREIGN KEY (`user_id`)
    REFERENCES `t3_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
