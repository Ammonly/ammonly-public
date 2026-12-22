-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Inventory - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_quotes_inventory
CREATE TABLE IF NOT EXISTS `c_mod_quotes_inventory` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `item_id` int(10) unsigned DEFAULT NULL,
  `group_name` varchar(128) DEFAULT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `item_name` varchar(255) NOT NULL DEFAULT '',
  `line_uuid` varchar(50) DEFAULT NULL,
  `currency` varchar(10) NOT NULL DEFAULT '',
  `exchange_rate` decimal(18,8) NOT NULL DEFAULT 1.00000000,
  `currency_rate_date` date DEFAULT NULL,
  `currency_table_no` varchar(64) DEFAULT NULL,
  `unit` varchar(32) NOT NULL DEFAULT 'pcs',
  `quantity_format` varchar(32) NOT NULL DEFAULT 'decimal_2',
  `quantity` decimal(18,4) NOT NULL DEFAULT 1.0000,
  `unit_price` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `net_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `discount_mode` varchar(20) NOT NULL DEFAULT 'individual',
  `discount_type` varchar(32) NOT NULL DEFAULT 'percentage',
  `discount_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`discount_snapshot_json`)),
  `price_after_discount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `purchase_cost` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `margin_percent` decimal(8,2) NOT NULL DEFAULT 0.00,
  `margin_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `tax_percent` decimal(5,2) NOT NULL DEFAULT 23.00,
  `tax_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `tax_mode` varchar(20) NOT NULL DEFAULT 'individual',
  `tax_rate_id` int(10) unsigned DEFAULT NULL,
  `tax_code` varchar(32) DEFAULT NULL,
  `gross_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `comment` text DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_quo_inv_record` (`record_id`),
  KEY `idx_quo_inv_record_sort` (`record_id`,`sort_order`,`id`),
  KEY `idx_quo_inv_record_group` (`record_id`,`group_name`),
  KEY `idx_quo_inv_item_id` (`item_id`),
  KEY `idx_quo_inv_tax_rate` (`tax_rate_id`),
  CONSTRAINT `fk_quotes_inv_record` FOREIGN KEY (`record_id`) REFERENCES `c_mod_quotes_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_orders_inventory
CREATE TABLE IF NOT EXISTS `c_mod_orders_inventory` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `item_id` int(10) unsigned DEFAULT NULL,
  `group_name` varchar(128) DEFAULT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `item_name` varchar(255) NOT NULL DEFAULT '',
  `line_uuid` varchar(50) DEFAULT NULL,
  `currency` varchar(10) NOT NULL DEFAULT '',
  `exchange_rate` decimal(18,8) NOT NULL DEFAULT 1.00000000,
  `currency_rate_date` date DEFAULT NULL,
  `currency_table_no` varchar(64) DEFAULT NULL,
  `unit` varchar(32) NOT NULL DEFAULT 'pcs',
  `quantity_format` varchar(32) NOT NULL DEFAULT 'decimal_2',
  `quantity` decimal(18,4) NOT NULL DEFAULT 1.0000,
  `unit_price` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `net_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `discount_percent` decimal(5,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `discount_mode` varchar(20) NOT NULL DEFAULT 'individual',
  `discount_type` varchar(32) NOT NULL DEFAULT 'percentage',
  `discount_snapshot_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`discount_snapshot_json`)),
  `price_after_discount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `purchase_cost` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `margin_percent` decimal(8,2) NOT NULL DEFAULT 0.00,
  `margin_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `tax_percent` decimal(5,2) NOT NULL DEFAULT 23.00,
  `tax_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `tax_mode` varchar(20) NOT NULL DEFAULT 'individual',
  `tax_rate_id` int(10) unsigned DEFAULT NULL,
  `tax_code` varchar(32) DEFAULT NULL,
  `gross_amount` decimal(28,8) NOT NULL DEFAULT 0.00000000,
  `paid_amount` decimal(19,2) NOT NULL DEFAULT 0.00,
  `payment_details_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`payment_details_json`)),
  `comment` text DEFAULT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_ord_inv_record` (`record_id`),
  KEY `idx_ord_inv_record_sort` (`record_id`,`sort_order`,`id`),
  KEY `idx_ord_inv_record_group` (`record_id`,`group_name`),
  KEY `idx_ord_inv_item_id` (`item_id`),
  KEY `idx_ord_inv_tax_rate` (`tax_rate_id`),
  CONSTRAINT `fk_orders_inv_record` FOREIGN KEY (`record_id`) REFERENCES `c_mod_orders_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: c_core_inventory_field_records
CREATE TABLE IF NOT EXISTS `c_core_inventory_field_records` (
    `id`             INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `module_id`      INT UNSIGNED     NOT NULL COMMENT 'Target module ID (e.g. Quotes)',
    `field_key`      VARCHAR(64)      NOT NULL COMMENT 'Column name in the inventory table',
    `label`          VARCHAR(128)     NOT NULL COMMENT 'Translation key or raw label',
    `uitype_id`      INT UNSIGNED     NOT NULL COMMENT 'Reference to UI Type',
    `is_mandatory`   TINYINT(1)       NOT NULL DEFAULT 0,
    `is_readonly`    TINYINT(1)       NOT NULL DEFAULT 0,
    `is_system`      TINYINT(1)       NOT NULL DEFAULT 0 COMMENT '1 = System reserved field (cannot delete)',
    `sort_order`     INT UNSIGNED     NOT NULL DEFAULT 10,
    `picklist_id`    INT UNSIGNED     NULL DEFAULT NULL COMMENT 'Reference to picklist if applicable',
    `input_pattern`  VARCHAR(512)     NULL DEFAULT NULL COMMENT 'Axis 1: Extended regex / <:fn:> pattern',
    `ui_widget`      VARCHAR(64)      NULL DEFAULT NULL COMMENT 'Axis 2: Visual UI/UX widget key',
    `validation_rules` JSON           NULL DEFAULT NULL COMMENT 'Declarative numeric/temporal field rules (#410)',
    `status`         VARCHAR(32)      NOT NULL DEFAULT 'active',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by`     INT UNSIGNED     NOT NULL,
    `owner`          INT UNSIGNED     NOT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_inv_mod_field` (`module_id`, `field_key`),
    KEY `idx_inv_field_module` (`module_id`),
    KEY `idx_inv_field_uitype` (`uitype_id`),
    KEY `idx_inv_field_created_by` (`created_by`),
    KEY `idx_inv_field_owner` (`owner`),
    KEY `idx_c_core_inventory_field_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `p_core_inventory_field_records` LIKE `c_core_inventory_field_records`;
CREATE TABLE IF NOT EXISTS `h_core_inventory_field_records` LIKE `c_core_inventory_field_records`;
CREATE TABLE IF NOT EXISTS `s_core_inventory_field_records` LIKE `c_core_inventory_field_records`;

-- Legacy cleanup: drop u_ and a_ views
