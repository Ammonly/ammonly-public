-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Customer - Tier 3 (`t3_`) Portal Read/Write Projections
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_contracts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `contract_no` varchar(64) NOT NULL,
  `contract_name` varchar(255) NOT NULL,
  `contract_type` varchar(64) NOT NULL DEFAULT 'sla_support',
  `sla_level` varchar(32) NOT NULL DEFAULT 'silver',
  `contract_status` varchar(32) NOT NULL DEFAULT 'active',
  `company_id` int(10) unsigned DEFAULT NULL,
  `contract_value_net` decimal(15,2) DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT '',
  `payment_terms_days` int(11) DEFAULT 14,
  `included_hours` decimal(8,2) NOT NULL DEFAULT 0.00,
  `used_hours_current_cycle` decimal(8,2) NOT NULL DEFAULT 0.00,
  `remaining_hours_current_cycle` decimal(8,2) NOT NULL DEFAULT 0.00,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_contract_no` (`contract_no`),
  KEY `idx_cms_contracts_comp` (`company_id`, `special_access`),
  KEY `idx_cms_contracts_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_sold_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `sold_item_no` varchar(64) DEFAULT NULL,
  `sold_item_name` varchar(255) NOT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `identifier` varchar(255) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `company_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `sold_date` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_cms_sold_items_no` (`sold_item_no`),
  KEY `idx_cms_sold_items_comp` (`company_id`, `special_access`),
  KEY `idx_cms_sold_items_ord` (`order_id`),
  KEY `idx_cms_sold_items_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_projects_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `project_name` varchar(255) NOT NULL,
  `project_status` varchar(32) NOT NULL DEFAULT 'planned',
  `company_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `progress` decimal(5,2) NOT NULL DEFAULT 0.00,
  `start_date` date DEFAULT NULL,
  `target_end_date` date DEFAULT NULL,
  `is_ephemeral` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `ephemeral_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_cms_projects_comp` (`company_id`, `special_access`),
  KEY `idx_cms_projects_contract` (`contract_id`, `special_access`),
  KEY `idx_cms_projects_ephemeral` (`is_ephemeral`, `ephemeral_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_calendar_appointments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `c_uid` varchar(255) NOT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `subject` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `start_date` datetime NOT NULL,
  `end_date` datetime NOT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'planned',
  `hold_expires_at` datetime DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_cal_uid` (`c_uid`),
  KEY `idx_cms_cal_cust` (`customer_id`, `special_access`),
  KEY `idx_cms_cal_slot` (`start_date`, `end_date`, `special_access`),
  KEY `idx_cms_cal_ord` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_kb_articles_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `article_no` varchar(64) NOT NULL,
  `title` varchar(255) NOT NULL,
  `summary` text DEFAULT NULL,
  `content_html` longtext DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `language_code` varchar(16) NOT NULL DEFAULT '*',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cms_kb_article_no` (`article_no`),
  KEY `idx_cms_kb_prod` (`product_id`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
