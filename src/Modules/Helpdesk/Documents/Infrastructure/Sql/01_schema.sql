-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Helpdesk Tier Module: Documents - Schema
-- ============================================================================

CREATE TABLE IF NOT EXISTS `h_mod_document_folders_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `folder_name` varchar(191) NOT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `color` varchar(32) NOT NULL DEFAULT 'blue',
  `icon_class` varchar(64) NOT NULL DEFAULT 'bi bi-folder2',
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `company_id` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_h_doc_fld_parent_sort` (`special_access`,`parent_id`,`sort_order`),
  KEY `idx_h_doc_fld_owner` (`owner`),
  KEY `idx_h_doc_fld_company` (`company_id`),
  KEY `idx_h_mod_document_folders_records_shared` (`is_shared`),
  CONSTRAINT `fk_h_doc_fld_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `h_mod_document_folders_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_documents_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `document_name` varchar(255) NOT NULL,
  `document_type` varchar(64) NOT NULL DEFAULT 'document',
  `document_status` varchar(64) NOT NULL DEFAULT 'draft',
  `folder_id` int(10) unsigned DEFAULT NULL,
  `expiry_date` date DEFAULT NULL,
  `extension` varchar(32) DEFAULT NULL,
  `link_url` varchar(500) DEFAULT NULL,
  `description` longtext DEFAULT NULL,
  `current_version` varchar(16) NOT NULL DEFAULT '1.0',
  `related_party_ref` varchar(64) DEFAULT NULL,
  `company_id` int(10) unsigned DEFAULT NULL,
  `partner_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `process_ref` varchar(64) DEFAULT NULL,
  `project_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `opportunity_id` int(10) unsigned DEFAULT NULL,
  `subprocess_ref` varchar(64) DEFAULT NULL,
  `stage_id` int(10) unsigned DEFAULT NULL,
  `task_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `file_path` varchar(500) DEFAULT NULL,
  `file_name` varchar(255) DEFAULT NULL,
  `file_size` bigint(20) unsigned DEFAULT NULL,
  `mime_type` varchar(128) DEFAULT NULL,
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=Synchronize document to CRM, 0=Helpdesk only',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_h_doc_type_status` (`document_type`,`document_status`),
  KEY `idx_h_doc_folder` (`folder_id`),
  KEY `idx_h_doc_owner` (`owner`),
  KEY `idx_h_doc_company` (`company_id`),
  KEY `idx_h_doc_contract` (`contract_id`),
  KEY `idx_h_doc_ticket` (`ticket_id`),
  KEY `idx_h_doc_special_access` (`special_access`),
  CONSTRAINT `fk_h_doc_company`
    FOREIGN KEY (`company_id`) REFERENCES `h_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_h_doc_fld`
    FOREIGN KEY (`folder_id`) REFERENCES `h_mod_document_folders_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_h_doc_contract`
    FOREIGN KEY (`contract_id`) REFERENCES `h_mod_contracts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_h_doc_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `h_mod_tickets_records` (`id`) ON DELETE SET NULL,
  KEY `idx_h_mod_documents_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_document_files_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `document_id` int(10) unsigned NOT NULL,
  `version_id` int(10) unsigned DEFAULT NULL,
  `file_name` varchar(255) NOT NULL,
  `file_path` varchar(500) NOT NULL,
  `file_size` bigint(20) unsigned NOT NULL DEFAULT 0,
  `file_extension` varchar(32) NOT NULL,
  `mime_type` varchar(128) NOT NULL,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_h_doc_files_doc` (`document_id`),
  KEY `idx_h_doc_files_version` (`version_id`),
  CONSTRAINT `fk_h_df_doc`
    FOREIGN KEY (`document_id`) REFERENCES `h_mod_documents_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_document_versions_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `document_id` int(10) unsigned NOT NULL,
  `version_number` varchar(16) NOT NULL,
  `version_type` varchar(16) NOT NULL DEFAULT 'minor',
  `version_tag` varchar(64) DEFAULT NULL,
  `change_summary` text DEFAULT NULL,
  `snapshot_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`snapshot_data`)),
  `is_current` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_h_doc_ver_doc` (`document_id`),
  CONSTRAINT `fk_h_dv_doc`
    FOREIGN KEY (`document_id`) REFERENCES `h_mod_documents_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_documents_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_doc_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_h_doc_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_h_doc_co_user` (`user_id`),
  KEY `idx_h_doc_co_structure` (`structure_id`),
  CONSTRAINT `fk_h_doc_co_record`
    FOREIGN KEY (`record_id`) REFERENCES `h_mod_documents_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
