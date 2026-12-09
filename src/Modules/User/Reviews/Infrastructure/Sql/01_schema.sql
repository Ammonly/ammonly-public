-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Reviews - Database Schema (Module 104)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_reviews_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `review_number` varchar(60) DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `review_status` varchar(32) NOT NULL DEFAULT 'pending',
  `review_source` varchar(40) NOT NULL DEFAULT 'shop_pdp',
  `rating` tinyint(3) unsigned NOT NULL DEFAULT 5,
  `author_name` varchar(128) NOT NULL,
  `author_email` varchar(255) DEFAULT NULL,
  `content` text NOT NULL,
  `pros` varchar(255) DEFAULT NULL,
  `cons` varchar(255) DEFAULT NULL,
  `seller_reply` text DEFAULT NULL,
  `seller_reply_at` datetime(6) DEFAULT NULL,
  `is_verified_purchase` tinyint(1) NOT NULL DEFAULT 1,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `shop_review_id` int(10) unsigned DEFAULT NULL,
  `tags` text DEFAULT NULL,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`shared_with` IS NULL OR json_valid(`shared_with`)),
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `status` varchar(40) NOT NULL DEFAULT 'active',
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `owner_type` varchar(20) NOT NULL DEFAULT 'user',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `is_system` tinyint(1) NOT NULL DEFAULT 0,
  `is_locked` tinyint(1) NOT NULL DEFAULT 0,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_crev_number` (`review_number`),
  UNIQUE KEY `uk_crev_shop_id` (`shop_review_id`),
  KEY `idx_crev_status` (`review_status`),
  KEY `idx_crev_rating` (`rating`),
  KEY `idx_crev_contact` (`contact_id`),
  KEY `idx_crev_company` (`company_id`),
  KEY `idx_crev_product` (`product_id`),
  KEY `idx_crev_service` (`service_id`),
  KEY `idx_crev_order` (`order_id`),
  KEY `idx_crev_owner` (`owner`, `special_access`),
  KEY `idx_c_mod_reviews_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_reviews_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_crev_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_crev_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_crev_co_user` (`user_id`, `record_id`),
  KEY `idx_crev_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_crev_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_reviews_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
