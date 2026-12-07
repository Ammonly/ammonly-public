-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Customer - Tier 4 (`s_`) ERP & Helpdesk Read/Write Mirrors
-- Ensures `usr_shop` Least-Privilege Isolation (Zero Cross-Tier `c_*`/`h_*` SQL)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `s_mod_quotes_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_quote_id` int(10) unsigned DEFAULT NULL,
  `quote_number` varchar(64) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `quote_stage` varchar(64) NOT NULL DEFAULT 'draft',
  `company_id` int(10) unsigned DEFAULT NULL,
  `crm_company_id` int(10) unsigned DEFAULT NULL,
  `user_id` int(10) unsigned DEFAULT NULL,
  `cart_id` int(10) unsigned DEFAULT NULL,
  `valid_until` date DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT 'EUR',
  `subtotal` decimal(15,2) NOT NULL DEFAULT 0.00,
  `tax_total` decimal(15,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(15,2) NOT NULL DEFAULT 0.00,
  `items_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`items_json`)),
  `rfq_notes` text DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_quote_num` (`quote_number`),
  KEY `idx_shop_quotes_user` (`user_id`, `special_access`),
  KEY `idx_shop_quotes_comp` (`company_id`, `special_access`),
  KEY `idx_shop_quotes_crm_comp` (`crm_company_id`, `special_access`),
  KEY `idx_shop_quotes_crm_id` (`crm_quote_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_contracts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_contract_id` int(10) unsigned DEFAULT NULL,
  `contract_no` varchar(64) NOT NULL,
  `contract_name` varchar(255) NOT NULL,
  `contract_type` varchar(64) NOT NULL DEFAULT 'sla_support',
  `sla_level` varchar(32) NOT NULL DEFAULT 'silver',
  `contract_status` varchar(32) NOT NULL DEFAULT 'active',
  `company_id` int(10) unsigned DEFAULT NULL,
  `crm_company_id` int(10) unsigned DEFAULT NULL,
  `contract_value_net` decimal(15,2) DEFAULT NULL,
  `currency` varchar(16) NOT NULL DEFAULT 'EUR',
  `payment_terms_days` int(11) DEFAULT 14,
  `included_hours` decimal(8,2) NOT NULL DEFAULT 0.00,
  `used_hours_current_cycle` decimal(8,2) NOT NULL DEFAULT 0.00,
  `remaining_hours_current_cycle` decimal(8,2) NOT NULL DEFAULT 0.00,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_contract_crm` (`crm_contract_id`),
  KEY `idx_shop_contracts_comp` (`company_id`, `special_access`),
  KEY `idx_shop_contracts_crm_comp` (`crm_company_id`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_sold_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_sold_item_id` int(10) unsigned DEFAULT NULL,
  `sold_item_no` varchar(64) DEFAULT NULL,
  `sold_item_name` varchar(255) NOT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `identifier` varchar(255) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `company_id` int(10) unsigned DEFAULT NULL,
  `crm_company_id` int(10) unsigned DEFAULT NULL,
  `order_id` int(10) unsigned DEFAULT NULL,
  `crm_order_id` int(10) unsigned DEFAULT NULL,
  `sold_date` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_sold_item_crm` (`crm_sold_item_id`),
  KEY `idx_shop_sold_items_comp` (`company_id`, `special_access`),
  KEY `idx_shop_sold_items_crm_comp` (`crm_company_id`, `special_access`),
  KEY `idx_shop_sold_items_ord` (`order_id`),
  KEY `idx_shop_sold_items_crm_ord` (`crm_order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_projects_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_project_id` int(10) unsigned DEFAULT NULL,
  `project_name` varchar(255) NOT NULL,
  `project_status` varchar(32) NOT NULL DEFAULT 'planned',
  `company_id` int(10) unsigned DEFAULT NULL,
  `crm_company_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `crm_contract_id` int(10) unsigned DEFAULT NULL,
  `progress` decimal(5,2) NOT NULL DEFAULT 0.00,
  `start_date` date DEFAULT NULL,
  `target_end_date` date DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_project_crm` (`crm_project_id`),
  KEY `idx_shop_projects_contract` (`contract_id`, `special_access`),
  KEY `idx_shop_projects_crm_contract` (`crm_contract_id`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_calendar_appointments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_event_id` int(10) unsigned DEFAULT NULL,
  `c_uid` varchar(255) NOT NULL,
  `customer_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `crm_company_id` int(10) unsigned DEFAULT NULL,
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
  UNIQUE KEY `uniq_shop_cal_uid` (`c_uid`),
  KEY `idx_shop_cal_cust` (`customer_id`, `special_access`),
  KEY `idx_shop_cal_slot` (`start_date`, `end_date`, `special_access`),
  KEY `idx_shop_cal_ord` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_complaint_comments_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `complaint_id` int(10) unsigned NOT NULL,
  `crm_comment_id` int(10) unsigned DEFAULT NULL,
  `helpdesk_comment_id` int(10) unsigned DEFAULT NULL,
  `content` text NOT NULL,
  `author_display_name` varchar(150) NOT NULL DEFAULT 'Customer',
  `author_origin_type` varchar(64) NOT NULL DEFAULT 'helpdesk_contact',
  `attachments_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`attachments_json`)),
  `is_synced` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_shop_comp_comments_parent` (`complaint_id`, `special_access`),
  KEY `idx_shop_comp_comments_crm` (`crm_comment_id`),
  CONSTRAINT `fk_shop_comp_comments_parent` FOREIGN KEY (`complaint_id`)
    REFERENCES `s_mod_complaints_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_kb_articles_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `crm_article_id` int(10) unsigned DEFAULT NULL,
  `article_no` varchar(64) NOT NULL,
  `title` varchar(255) NOT NULL,
  `summary` text DEFAULT NULL,
  `content_html` longtext DEFAULT NULL,
  `product_id` int(10) unsigned DEFAULT NULL,
  `crm_product_id` int(10) unsigned DEFAULT NULL,
  `service_id` int(10) unsigned DEFAULT NULL,
  `language_code` varchar(16) NOT NULL DEFAULT '*',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_shop_kb_crm` (`crm_article_id`),
  KEY `idx_shop_kb_prod` (`product_id`, `special_access`),
  KEY `idx_shop_kb_crm_prod` (`crm_product_id`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
