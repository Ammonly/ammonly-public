-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Checkout - Entities Schema
-- Table prefix: s_
-- ============================================================================

-- Table: s_mod_orders_records (Storefront Orders)
CREATE TABLE IF NOT EXISTS `s_mod_orders_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `order_number` varchar(32) NOT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `order_type` enum('b2c','b2b') NOT NULL DEFAULT 'b2c',
  `status` enum('new','confirmed','paid','processing','shipped','delivered','cancelled')
    NOT NULL DEFAULT 'new',
  `company_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  `billing_address` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`billing_address`)),
  `shipping_address` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`shipping_address`)),
  `shipping_method` varchar(64) NOT NULL DEFAULT 'courier',
  `shipping_cost_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `shipping_tax_rate` decimal(6,2) DEFAULT NULL,
  `payment_method` varchar(64) NOT NULL DEFAULT 'transfer',
  `payment_status` enum('pending','paid','failed','refunded') NOT NULL DEFAULT 'pending',
  `paid_amount_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `payment_transaction_id` varchar(128) DEFAULT NULL,
  `coupon_code` varchar(64) DEFAULT NULL,
  `gift_card_code` varchar(64) DEFAULT NULL,
  `discount_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `ewallet_used_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `vies_consultation_number` varchar(64) DEFAULT NULL,
  `ksef_reference_number` varchar(64) DEFAULT NULL,
  `total_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total_tax` decimal(15,2) NOT NULL DEFAULT 0.00,
  `total_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `currency` varchar(3) NOT NULL DEFAULT 'EUR',
  `exchange_rate` decimal(18,8) NOT NULL DEFAULT 1.00000000,
  `currency_table_no` varchar(64) DEFAULT NULL,
  `currency_rate_date` date DEFAULT NULL,
  `crm_order_id` int(10) unsigned DEFAULT NULL,
  `tracking_number` varchar(64) DEFAULT NULL,
  `carrier_url` varchar(255) DEFAULT NULL,
  `requested_delivery_date` date DEFAULT NULL,
  `split_shipment_mode` varchar(32) NOT NULL DEFAULT 'complete',
  `delivered_at` datetime(6) DEFAULT NULL,
  `review_invited_at` datetime(6) DEFAULT NULL,
  `customer_note` text DEFAULT NULL,
  `terms_accepted_at` datetime(6) DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  `is_ephemeral` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `ephemeral_expires_at` DATETIME DEFAULT NULL,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_order_num` (`order_number`),
  KEY `idx_shop_orders_user` (`user_id`),
  KEY `idx_shop_orders_owner` (`owner`),
  KEY `idx_shop_orders_status` (`status`),
  KEY `idx_shop_orders_crm_id` (`crm_order_id`),
  KEY `idx_shop_orders_contact` (`contact_id`),
  KEY `idx_shop_orders_comp` (`company_id`),
  KEY `idx_shop_orders_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`),
  CONSTRAINT `fk_shop_ord_user` FOREIGN KEY (`user_id`)
    REFERENCES `s_mod_users_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_shop_ord_contact` FOREIGN KEY (`contact_id`)
    REFERENCES `s_mod_contacts_records` (`id`),
  CONSTRAINT `fk_shop_ord_company` FOREIGN KEY (`company_id`)
    REFERENCES `s_mod_companies_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_order_items_records (Order items snapshots)
CREATE TABLE IF NOT EXISTS `s_mod_order_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int(10) unsigned NOT NULL,
  `item_type` enum('product','service') NOT NULL DEFAULT 'product',
  `product_id` int(10) unsigned DEFAULT NULL,
  `variant_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `sku` varchar(64) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `unit_price_net` decimal(15,2) NOT NULL DEFAULT 0.00,
  `unit_price_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `tax_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `total_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `attributes_snapshot` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attributes_snapshot`)),
  PRIMARY KEY (`id`),
  KEY `idx_shop_ord_item_ord` (`order_id`),
  CONSTRAINT `fk_shop_ord_item_order` FOREIGN KEY (`order_id`)
    REFERENCES `s_mod_orders_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: s_mod_order_payment_transactions_records (gateway transactions already settled against an order)
CREATE TABLE IF NOT EXISTS `s_mod_order_payment_transactions_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` int(10) unsigned NOT NULL,
  `transaction_id` varchar(128) NOT NULL,
  `amount_gross` decimal(15,2) NOT NULL DEFAULT 0.00,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_ord_pay_tx` (`order_id`, `transaction_id`),
  CONSTRAINT `fk_shop_ord_pay_tx_order` FOREIGN KEY (`order_id`)
    REFERENCES `s_mod_orders_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
