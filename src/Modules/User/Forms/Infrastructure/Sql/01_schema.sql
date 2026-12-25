-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Forms - Schema (CRM Tier 3: Module 145)
-- Unified immutable append-only form submission & GDPR consent event ledger
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_form_submissions_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_uuid` CHAR(36) NOT NULL,
  `form_key` VARCHAR(96) NOT NULL DEFAULT 'default_form',
  `form_type` VARCHAR(32) NOT NULL DEFAULT 'custom',
  `page_id` INT UNSIGNED DEFAULT NULL,
  `contact_id` INT UNSIGNED DEFAULT NULL,
  `company_id` INT UNSIGNED DEFAULT NULL,
  `campaign_id` INT UNSIGNED DEFAULT NULL,
  `inquiry_id` INT UNSIGNED DEFAULT NULL,
  `ticket_id` INT UNSIGNED DEFAULT NULL,
  `campaign_public_name` VARCHAR(191) DEFAULT NULL,
  `target_module` VARCHAR(64) DEFAULT NULL,
  `target_record_id` INT UNSIGNED DEFAULT NULL,
  `company_name` VARCHAR(191) DEFAULT NULL,
  `first_name` VARCHAR(64) NOT NULL DEFAULT '',
  `last_name` VARCHAR(64) DEFAULT NULL,
  `email` VARCHAR(191) DEFAULT NULL,
  `phone` VARCHAR(64) DEFAULT NULL,
  `submission_status` VARCHAR(32) NOT NULL DEFAULT 'accepted',
  `requested_action` VARCHAR(32) NOT NULL DEFAULT 'submit',
  `error_reason` VARCHAR(64) DEFAULT NULL,
  `occurred_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` VARCHAR(512) DEFAULT NULL,
  `source` VARCHAR(64) NOT NULL DEFAULT 'cms_form',
  `source_url` VARCHAR(512) DEFAULT NULL,
  `language_code` VARCHAR(12) NOT NULL DEFAULT 'en',
  `consent_version` VARCHAR(64) DEFAULT NULL,
  `consents_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`consents_json` IS NULL OR json_valid(`consents_json`)),
  `payload_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`payload_json` IS NULL OR json_valid(`payload_json`)),
  `context_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`context_json` IS NULL OR json_valid(`context_json`)),
  `raw_contact_payload_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`raw_contact_payload_json` IS NULL OR json_valid(`raw_contact_payload_json`)),
  `is_pinned` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
  `owner` INT UNSIGNED NOT NULL DEFAULT 1,
  `shared_with` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`shared_with` IS NULL OR json_valid(`shared_with`)),
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_forms_event_uuid` (`event_uuid`),
  KEY `idx_c_forms_key_acc_occ` (`form_key`, `special_access`, `occurred_at`, `id`),
  KEY `idx_c_forms_type_status_occ` (`form_type`, `submission_status`, `special_access`, `occurred_at`),
  KEY `idx_c_forms_email_acc_occ` (`email`, `special_access`, `occurred_at`, `id`),
  KEY `idx_c_forms_cnt_cmp_acc_occ` (`contact_id`, `campaign_id`, `special_access`, `occurred_at`, `id`),
  KEY `idx_c_forms_cmp_cnt_acc_occ` (`campaign_id`, `contact_id`, `special_access`, `occurred_at`, `id`),
  KEY `idx_c_forms_company_acc_occ` (`company_id`, `special_access`, `occurred_at`),
  KEY `idx_c_forms_inquiry_acc_occ` (`inquiry_id`, `special_access`, `occurred_at`),
  KEY `idx_c_forms_ticket_acc_occ` (`ticket_id`, `special_access`, `occurred_at`),
  KEY `idx_c_forms_status_acc_occ` (`submission_status`, `special_access`, `occurred_at`),
  KEY `idx_c_forms_owner_access` (`owner`, `special_access`),
  KEY `idx_c_forms_created_by` (`created_by`),
  KEY `idx_c_mod_form_submissions_records_shared` (`is_shared`),
  CONSTRAINT `fk_c_forms_contact`
    FOREIGN KEY (`contact_id`) REFERENCES `c_mod_contacts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_c_forms_company`
    FOREIGN KEY (`company_id`) REFERENCES `c_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_c_forms_campaign`
    FOREIGN KEY (`campaign_id`) REFERENCES `c_mod_campaigns_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_c_forms_inquiry`
    FOREIGN KEY (`inquiry_id`) REFERENCES `c_mod_inquiries_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_c_forms_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `c_mod_tickets_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_c_forms_created_by`
    FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_c_forms_owner`
    FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_form_submissions_records_co_owners` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `record_id` INT UNSIGNED NOT NULL,
  `owner_type` ENUM('user','structure') NOT NULL DEFAULT 'user',
  `user_id` INT UNSIGNED DEFAULT NULL,
  `structure_id` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_fsub_co_user` (`record_id`, `owner_type`, `user_id`),
  UNIQUE KEY `uk_fsub_co_structure` (`record_id`, `owner_type`, `structure_id`),
  KEY `idx_fsub_co_user` (`user_id`, `record_id`),
  KEY `idx_fsub_co_structure` (`structure_id`, `record_id`),
  CONSTRAINT `fk_fsub_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `c_mod_form_submissions_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_form_stats_daily` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `stat_date` DATE NOT NULL,
  `form_key` VARCHAR(96) NOT NULL,
  `page_id` INT UNSIGNED DEFAULT NULL,
  `views_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `accepted_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `confirmed_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `materialized_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `rejected_spam_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `rejected_validation_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_form_stats_date_key` (`stat_date`, `form_key`),
  KEY `idx_c_form_stats_key_date` (`form_key`, `stat_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_rel_campaigns_forms_records` (
  `campaign_id` INT UNSIGNED NOT NULL,
  `form_submission_id` INT UNSIGNED NOT NULL,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (`campaign_id`, `form_submission_id`),
  KEY `idx_rel_cmpg_frm_submission` (`form_submission_id`, `campaign_id`),
  CONSTRAINT `fk_rel_cmpg_frm_campaign`
    FOREIGN KEY (`campaign_id`) REFERENCES `c_mod_campaigns_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rel_cmpg_frm_submission`
    FOREIGN KEY (`form_submission_id`) REFERENCES `c_mod_form_submissions_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
