-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Opportunities - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_opportunities_records
CREATE TABLE IF NOT EXISTS `c_mod_opportunities_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `opportunity_number` varchar(64) NOT NULL,
  `subject` varchar(255) NOT NULL,
  `opportunity_status` varchar(64) NOT NULL DEFAULT 'verification',
  `opportunity_type` varchar(64) NOT NULL DEFAULT 'new_sale',
  `tags` text DEFAULT NULL COMMENT 'JSON array of assigned user tags',
  `parent_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `partner_id` int(10) unsigned DEFAULT NULL,
  `inquiry_id` int(10) unsigned DEFAULT NULL,
  `cart_id` int(10) unsigned DEFAULT NULL,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `value` decimal(19,4) NOT NULL DEFAULT 0.0000,
  `probability` tinyint(3) unsigned NOT NULL DEFAULT 10,
  `weighted_value` decimal(19,4) NOT NULL DEFAULT 0.0000,
  `estimated_cost` decimal(19,4) NOT NULL DEFAULT 0.0000,
  `estimated_margin` decimal(19,4) NOT NULL DEFAULT 0.0000,
  `billing_interval` varchar(32) NOT NULL DEFAULT 'one_time',
  `status_reason` varchar(64) DEFAULT NULL,
  `stage_entered_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `currency` varchar(16) NOT NULL DEFAULT 'PLN',
  `currency_id` int(10) unsigned NOT NULL DEFAULT 1,
  `description` text DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_opp_number` (`opportunity_number`),
  KEY `idx_opp_status` (`opportunity_status`),
  KEY `idx_opp_stage_sla` (`opportunity_status`,`stage_entered_at`),
  KEY `idx_opp_billing` (`billing_interval`),
  KEY `idx_opp_type` (`opportunity_type`),
  KEY `idx_opp_parent` (`parent_id`),
  KEY `idx_opp_company` (`company_id`),
  KEY `idx_opp_partner` (`partner_id`),
  KEY `idx_opp_inquiry` (`inquiry_id`),
  KEY `idx_opp_cart` (`cart_id`),
  KEY `idx_opp_dates` (`start_date`,`end_date`),
  KEY `idx_opp_currency` (`currency_id`),
  KEY `idx_opp_owner` (`owner`),
  KEY `idx_opp_created_by` (`created_by`),
  CONSTRAINT `fk_opp_company` FOREIGN KEY (`company_id`) REFERENCES `c_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_opp_created_by` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_opp_owner` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_opp_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `c_mod_opportunities_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_opp_partner` FOREIGN KEY (`partner_id`) REFERENCES `c_mod_partners_records` (`id`) ON DELETE SET NULL,
  KEY `idx_c_mod_opportunities_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_rel_opportunities_contacts_records
CREATE TABLE IF NOT EXISTS `c_rel_opportunities_contacts_records` (
  `opportunity_id` int(10) unsigned NOT NULL,
  `contact_id` int(10) unsigned NOT NULL,
  `role` varchar(64) NOT NULL DEFAULT 'decision_maker',
  PRIMARY KEY (`opportunity_id`,`contact_id`),
  KEY `idx_rel_opp_cnt_contact` (`contact_id`),
  CONSTRAINT `fk_rel_oc_contact`
    FOREIGN KEY (`contact_id`) REFERENCES `c_mod_contacts_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_oc_opportunity`
    FOREIGN KEY (`opportunity_id`) REFERENCES `c_mod_opportunities_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_rel_opportunities_documents_records
CREATE TABLE IF NOT EXISTS `c_rel_opportunities_documents_records` (
  `opportunity_id` int(10) unsigned NOT NULL,
  `document_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`opportunity_id`,`document_id`),
  KEY `idx_rel_opp_doc_document` (`document_id`),
  CONSTRAINT `fk_rel_od_document`
    FOREIGN KEY (`document_id`) REFERENCES `c_mod_documents_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_od_opportunity`
    FOREIGN KEY (`opportunity_id`) REFERENCES `c_mod_opportunities_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_rel_opportunities_emails_records
CREATE TABLE IF NOT EXISTS `c_rel_opportunities_emails_records` (
  `opportunity_id` int(10) unsigned NOT NULL,
  `email_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`opportunity_id`,`email_id`),
  KEY `idx_rel_opp_eml_email` (`email_id`),
  CONSTRAINT `fk_rel_oe_email` FOREIGN KEY (`email_id`) REFERENCES `c_mod_emails_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_oe_opportunity`
    FOREIGN KEY (`opportunity_id`) REFERENCES `c_mod_opportunities_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_rel_opportunities_products_records
CREATE TABLE IF NOT EXISTS `c_rel_opportunities_products_records` (
  `opportunity_id` int(10) unsigned NOT NULL,
  `product_id` int(10) unsigned NOT NULL,
  `quantity` decimal(12,4) NOT NULL DEFAULT 1.0000,
  `price` decimal(19,4) NOT NULL DEFAULT 0.0000,
  PRIMARY KEY (`opportunity_id`,`product_id`),
  KEY `idx_rel_opp_prd_product` (`product_id`),
  CONSTRAINT `fk_rel_op_opportunity`
    FOREIGN KEY (`opportunity_id`) REFERENCES `c_mod_opportunities_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_op_product` FOREIGN KEY (`product_id`) REFERENCES `c_mod_products_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_rel_opportunities_services_records
CREATE TABLE IF NOT EXISTS `c_rel_opportunities_services_records` (
  `opportunity_id` int(10) unsigned NOT NULL,
  `service_id` int(10) unsigned NOT NULL,
  `quantity` decimal(12,4) NOT NULL DEFAULT 1.0000,
  `price` decimal(19,4) NOT NULL DEFAULT 0.0000,
  PRIMARY KEY (`opportunity_id`,`service_id`),
  KEY `idx_rel_opp_srv_service` (`service_id`),
  CONSTRAINT `fk_rel_os_opportunity`
    FOREIGN KEY (`opportunity_id`) REFERENCES `c_mod_opportunities_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_os_service` FOREIGN KEY (`service_id`) REFERENCES `c_mod_services_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Drop legacy compatibility views
