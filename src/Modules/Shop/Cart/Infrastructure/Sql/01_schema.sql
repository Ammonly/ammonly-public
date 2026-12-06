-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Cart - Entities Schema
-- Table prefix: s_
-- ============================================================================

-- Table: s_mod_companies_records (B2B buyer entities synchronized with CRM Companies)
CREATE TABLE IF NOT EXISTS `s_mod_companies_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_company_id` int(10) unsigned DEFAULT NULL,
  `parent_company_id` int(10) unsigned DEFAULT NULL,
  `company_name` varchar(255) NOT NULL,
  `vat_id` varchar(32) NOT NULL COMMENT 'NIP / Tax identification number',
  `country_code` varchar(2) NOT NULL DEFAULT '',
  `street` varchar(128) DEFAULT NULL,
  `building_number` varchar(32) DEFAULT NULL,
  `apartment_number` varchar(32) DEFAULT NULL,
  `postal_code` varchar(16) DEFAULT NULL,
  `city` varchar(64) DEFAULT NULL,
  `email` varchar(191) DEFAULT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `credit_limit_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `credit_used_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `buyer_spend_limit_gross` decimal(15,2) DEFAULT NULL,
  `payment_term_days` smallint(5) unsigned NOT NULL DEFAULT 0,
  `is_verified` tinyint(1) unsigned NOT NULL DEFAULT 0
    COMMENT 'Curated CRM company (1) vs. self-declared at checkout (0); only verified rows feed VAT ID autofill',
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_shop_companies_crm_id` (`crm_company_id`),
  KEY `idx_shop_companies_vat` (`vat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_contacts_records (B2C buyer entities synchronized with CRM Contacts)
CREATE TABLE IF NOT EXISTS `s_mod_contacts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_contact_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `is_b2b_verified` tinyint(1) NOT NULL DEFAULT 0,
  `is_b2b_approver` tinyint(1) NOT NULL DEFAULT 0,
  `b2b_role` enum('buyer','approver') NOT NULL DEFAULT 'buyer',
  `first_name` varchar(64) NOT NULL,
  `last_name` varchar(64) NOT NULL,
  `email` varchar(191) NOT NULL,
  `phone` varchar(32) DEFAULT NULL,
  `street` varchar(128) DEFAULT NULL,
  `building_number` varchar(32) DEFAULT NULL,
  `apartment_number` varchar(32) DEFAULT NULL,
  `postal_code` varchar(16) DEFAULT NULL,
  `city` varchar(64) DEFAULT NULL,
  `country_code` varchar(2) NOT NULL DEFAULT '',
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_shop_contacts_crm_id` (`crm_contact_id`),
  KEY `idx_shop_contacts_company` (`company_id`),
  KEY `idx_shop_contacts_email` (`email`),
  CONSTRAINT `fk_shop_contact_comp` FOREIGN KEY (`company_id`)
    REFERENCES `s_mod_companies_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_cart_records (Guest and authenticated customer carts)
CREATE TABLE IF NOT EXISTS `s_mod_cart_records` (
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
  `crm_cart_id` int(10) unsigned DEFAULT NULL,
  `currency` varchar(3) NOT NULL DEFAULT 'EUR',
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
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_cart_token` (`session_token`),
  KEY `idx_shop_cart_user` (`user_id`),
  KEY `idx_shop_cart_contact` (`contact_id`),
  KEY `idx_shop_cart_crm` (`crm_cart_id`),
  KEY `idx_shop_cart_status` (`cart_status`, `last_activity_at`),
  KEY `idx_shop_cart_recovery` (`recovery_sent_at`, `updated_at`),
  KEY `idx_shop_cart_expires` (`expires_at`),
  CONSTRAINT `fk_shop_cart_user` FOREIGN KEY (`user_id`)
    REFERENCES `s_mod_users_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_cart_items_records (Cart line items with recalculations)
CREATE TABLE IF NOT EXISTS `s_mod_cart_items_records` (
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
  KEY `idx_shop_cart_item_cart` (`cart_id`),
  KEY `idx_shop_cart_item_prod` (`product_id`),
  KEY `idx_shop_cart_item_var` (`variant_id`),
  CONSTRAINT `fk_shop_item_cart` FOREIGN KEY (`cart_id`)
    REFERENCES `s_mod_cart_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_shop_item_prod` FOREIGN KEY (`product_id`)
    REFERENCES `s_mod_products_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_shop_item_var` FOREIGN KEY (`variant_id`)
    REFERENCES `s_mod_product_variants_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Note: `s_core_sync_outbox` is provisioned canonically via `LIKE p_core_sync_outbox`
-- in `src/Core/Api/Infrastructure/Sql/01_schema.sql`.
