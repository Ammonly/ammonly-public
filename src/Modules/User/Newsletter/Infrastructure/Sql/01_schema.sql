-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Newsletter - Schema (CRM Tier 3: Module 95)
-- Single-email subscriber registry with multi-category dictionary preferences
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_newsletter_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `first_name` VARCHAR(64) NOT NULL,
  `last_name` VARCHAR(64) DEFAULT NULL,
  `email` VARCHAR(191) NOT NULL,
  `categories` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`categories`)),
  `newsletter_status` VARCHAR(32) NOT NULL DEFAULT 'pending_confirmation',
  `related_party_ref` VARCHAR(128) DEFAULT NULL COMMENT 'Polymorphic: companies:id or partners:id',
  `company_id` INT UNSIGNED DEFAULT NULL,
  `partner_id` INT UNSIGNED DEFAULT NULL,
  `contact_id` INT UNSIGNED DEFAULT NULL,
  `source` VARCHAR(64) NOT NULL DEFAULT 'crm',
  `language_code` VARCHAR(12) NOT NULL DEFAULT 'pl',
  `consent_version` VARCHAR(32) DEFAULT NULL,
  `category_states_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`category_states_json` IS NULL OR json_valid(`category_states_json`)),
  `subscribed_at` DATETIME(6) DEFAULT NULL,
  `confirmed_at` DATETIME(6) DEFAULT NULL,
  `unsubscribed_at` DATETIME(6) DEFAULT NULL,
  `is_pinned` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
  `owner` INT UNSIGNED NOT NULL DEFAULT 1,
  `co_owners` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`co_owners` IS NULL OR json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_newsletter_email` (`email`),
  KEY `idx_c_newsletter_status_access_created` (`newsletter_status`, `special_access`, `created_at`),
  KEY `idx_c_newsletter_contact` (`contact_id`),
  KEY `idx_c_newsletter_company` (`company_id`),
  KEY `idx_c_newsletter_partner` (`partner_id`),
  KEY `idx_c_newsletter_related_party` (`related_party_ref`),
  KEY `idx_c_newsletter_owner_access` (`owner`, `special_access`),
  KEY `idx_c_newsletter_created_by` (`created_by`),
  CONSTRAINT `fk_c_newsletter_contact`
    FOREIGN KEY (`contact_id`) REFERENCES `c_mod_contacts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_c_newsletter_company`
    FOREIGN KEY (`company_id`) REFERENCES `c_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_c_newsletter_partner`
    FOREIGN KEY (`partner_id`) REFERENCES `c_mod_partners_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_c_newsletter_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_c_newsletter_owner`
    FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  KEY `idx_c_mod_newsletter_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_newsletter_records_co_owners` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `record_id` INT UNSIGNED NOT NULL,
  `owner_type` ENUM('user','structure') NOT NULL DEFAULT 'user',
  `user_id` INT UNSIGNED DEFAULT NULL,
  `structure_id` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_nwl_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_nwl_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_nwl_co_user` (`user_id`, `record_id`),
  KEY `idx_nwl_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_nwl_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `c_mod_newsletter_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
