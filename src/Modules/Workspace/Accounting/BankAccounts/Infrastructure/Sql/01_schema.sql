-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/BankAccounts - Database Schema (CRM Tier 3: #110)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `t2_mod_bank_accounts_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `account_label` varchar(160) NOT NULL,
  `owner_type` varchar(32) NOT NULL DEFAULT 'own_organization'
    COMMENT 'own_organization, factor, customer, supplier',
  `structure_id` int(10) unsigned DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `supplier_id` int(10) unsigned DEFAULT NULL,
  `account_number_iban` varchar(48) NOT NULL COMMENT 'FA(3) TRachunekBankowy NrRB (10..34 chars)',
  `swift_bic` varchar(16) DEFAULT NULL COMMENT 'FA(3) TRachunekBankowy SWIFT (8..11 chars)',
  `bank_name` varchar(160) DEFAULT NULL COMMENT 'FA(3) TRachunekBankowy NazwaBanku',
  `currency` varchar(16) NOT NULL DEFAULT '',
  `own_bank_account_type` tinyint(1) unsigned NOT NULL DEFAULT 0
    COMMENT '0=Standard corporate, 1..3=FA(3) RachunekWlasnyBanku',
  `invoice_account_description` varchar(255) DEFAULT NULL COMMENT 'FA(3) TRachunekBankowy OpisRachunku',
  `is_default` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `is_split_payment_ready` tinyint(1) unsigned NOT NULL DEFAULT 1,
  `whitelist_status` varchar(32) NOT NULL DEFAULT 'not_checked'
    COMMENT 'not_checked, verified_active, not_listed, foreign_account',
  `whitelist_request_id` varchar(64) DEFAULT NULL,
  `whitelist_checked_at` datetime(6) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `is_shared` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `shared_with` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`shared_with`)),
  PRIMARY KEY (`id`),
  KEY `idx_t2_bnk_owner_type` (`owner_type`, `is_default`, `special_access`),
  KEY `idx_t2_bnk_structure` (`structure_id`, `currency`, `is_default`),
  KEY `idx_t2_bnk_company` (`company_id`),
  KEY `idx_t2_bnk_supplier` (`supplier_id`),
  KEY `idx_t2_bnk_iban` (`account_number_iban`),
  KEY `fk_t2_bnk_created_by` (`created_by`),
  KEY `fk_t2_bnk_owner` (`owner`),
  CONSTRAINT `fk_t2_bnk_created_by` FOREIGN KEY (`created_by`) REFERENCES `t2_mod_users_records` (`id`),
  CONSTRAINT `fk_t2_bnk_owner` FOREIGN KEY (`owner`) REFERENCES `t2_mod_users_records` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_bank_accounts_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_bnk_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_bnk_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_bnk_co_user` (`user_id`,`record_id`),
  KEY `idx_bnk_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_bnk_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_bank_accounts_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_bank_accounts_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_t2_bnk_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_t2_bnk_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_t2_bnk_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `t2_mod_bank_accounts_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
