-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Companies - Entities Schema (Module 126)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t3_mod_companies_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `parent_company_id` int(10) unsigned DEFAULT NULL,
  `company_name` varchar(255) NOT NULL,
  `vat_id` varchar(32) NOT NULL COMMENT 'Tax identification number',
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
    COMMENT 'Curated Workspace company (1) vs. self-declared at checkout (0)',
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_cms_companies_vat` (`vat_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t3_mod_companies_tags` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `record_id`  INT UNSIGNED NOT NULL COMMENT 'FK to mod_companies_records.id',
    `tag_id`     INT UNSIGNED NOT NULL COMMENT 'FK to core_tag_value_records.id',
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_cms_companies_tags_record_tag` (`record_id`, `tag_id`),
    KEY `idx_cms_companies_tags_tag_record`       (`tag_id`, `record_id`),
    KEY `idx_cms_companies_tags_record_id`        (`record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
