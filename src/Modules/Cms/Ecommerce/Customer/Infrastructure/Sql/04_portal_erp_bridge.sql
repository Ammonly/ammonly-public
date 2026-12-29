-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Customer - Portal B2B Shopping Lists
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_shopping_lists_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `customer_id` int(10) unsigned NOT NULL,
  `list_name` varchar(128) NOT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_cms_slist_cust` (`customer_id`, `special_access`),
  KEY `idx_cms_slist_access_cust` (`special_access`, `customer_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_shopping_list_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `list_id` int(10) unsigned NOT NULL,
  `item_type` enum('product','service') NOT NULL DEFAULT 'product',
  `product_id` int(10) unsigned DEFAULT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `item_name` varchar(255) NOT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_cms_slist_items_parent` (`list_id`),
  KEY `idx_cms_slist_items_access_list` (`special_access`, `list_id`, `created_at`),
  CONSTRAINT `fk_cms_slist_items_parent` FOREIGN KEY (`list_id`)
    REFERENCES `t3_mod_shopping_lists_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
