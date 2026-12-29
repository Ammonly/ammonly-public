-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Quotes - Entities Schema (Module 139)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_quotes_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `quote_number` varchar(64) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `quote_stage` varchar(64) NOT NULL DEFAULT 'draft',
  `company_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `cart_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `ordered_at` datetime(6) DEFAULT NULL,
  `valid_until` date DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT '',
  `subtotal` decimal(15,2) NOT NULL DEFAULT 0.00,
  `tax_total` decimal(15,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(15,2) NOT NULL DEFAULT 0.00,
  `items_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`items_json`)),
  `rfq_notes` text DEFAULT NULL,
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_quote_num` (`quote_number`),
  KEY `idx_cms_quotes_user` (`user_id`, `special_access`),
  KEY `idx_cms_quotes_comp` (`company_id`, `special_access`),
  KEY `idx_cms_quotes_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  KEY `idx_cms_quotes_order` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
