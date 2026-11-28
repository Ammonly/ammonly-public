-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Sold Items - Schema (Module 2092)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_sold_items_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `sold_item_no` varchar(64) DEFAULT NULL,
  `sold_item_name` varchar(255) NOT NULL,
  `item_type` varchar(32) NOT NULL DEFAULT 'product',
  `status` varchar(32) NOT NULL DEFAULT 'active',
  `company_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `identifier` varchar(255) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `sold_date` date DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `short_description` text DEFAULT NULL,
  `full_description` mediumtext DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_sold_items_no` (`sold_item_no`),
  KEY `idx_h_sold_items_special_access` (`special_access`),
  KEY `idx_h_sold_items_type_list` (`special_access`,`item_type`,`id`),
  KEY `idx_h_sold_items_status` (`status`),
  KEY `idx_h_sold_items_company` (`company_id`),
  KEY `idx_h_sold_items_contract` (`contract_id`),
  KEY `idx_h_sold_items_ticket` (`ticket_id`),
  KEY `idx_h_sold_items_identifier` (`identifier`),
  KEY `idx_h_sold_items_dates` (`sold_date`,`expiry_date`),
  KEY `idx_h_sold_items_owner` (`owner`),
  KEY `idx_h_mod_sold_items_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_sold_items_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_sitm_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_h_sitm_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_h_sitm_co_user` (`user_id`),
  KEY `idx_h_sitm_co_structure` (`structure_id`),
  CONSTRAINT `fk_h_sitm_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `h_mod_sold_items_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
