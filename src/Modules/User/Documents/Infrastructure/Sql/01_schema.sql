-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Documents - Schema (Part 1)
-- ============================================================================

-- Table: c_mod_document_folders_records
CREATE TABLE IF NOT EXISTS `c_mod_document_folders_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `folder_name` varchar(191) NOT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `color` varchar(32) NOT NULL DEFAULT 'blue',
  `icon_class` varchar(64) NOT NULL DEFAULT 'bi bi-folder2',
  `sort_order` int(10) unsigned NOT NULL DEFAULT 10,
  `company_id` int(10) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_c_doc_fld_parent_sort` (`special_access`,`parent_id`,`sort_order`),
  KEY `idx_c_doc_fld_owner` (`owner`),
  KEY `idx_c_doc_fld_company` (`company_id`),
  KEY `idx_c_mod_document_folders_records_shared` (`is_shared`),
  CONSTRAINT `fk_c_doc_fld_parent`
    FOREIGN KEY (`parent_id`) REFERENCES `c_mod_document_folders_records` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_documents_records
CREATE TABLE IF NOT EXISTS `c_mod_documents_records` (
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
  `related_party_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: companies, partners, contacts',
  `company_id` int(10) unsigned DEFAULT NULL,
  `partner_id` int(10) unsigned DEFAULT NULL,
  `contact_id` int(10) unsigned DEFAULT NULL,
  `process_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: contracts, projects',
  `project_id` int(10) unsigned DEFAULT NULL,
  `contract_id` int(10) unsigned DEFAULT NULL,
  `opportunity_id` int(10) unsigned DEFAULT NULL,
  `subprocess_ref` varchar(64) DEFAULT NULL COMMENT 'Polymorphic: tickets, project_tasks',
  `stage_id` int(10) unsigned DEFAULT NULL,
  `task_id` int(10) unsigned DEFAULT NULL,
  `ticket_id` int(10) unsigned DEFAULT NULL,
  `is_sync_enabled` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1=Synchronize document to Helpdesk, 0=Internal CRM only',
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived, 3=Deleted',
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_doc_type_status` (`document_type`,`document_status`),
  KEY `idx_doc_folder` (`folder_id`),
  KEY `idx_doc_owner` (`owner`),
  KEY `idx_doc_expiry` (`expiry_date`),
  KEY `idx_doc_related_party` (`related_party_ref`),
  KEY `idx_doc_company` (`company_id`),
  KEY `idx_doc_partner` (`partner_id`),
  KEY `idx_doc_contact` (`contact_id`),
  KEY `idx_doc_process` (`process_ref`),
  KEY `idx_doc_project` (`project_id`),
  KEY `idx_doc_contract` (`contract_id`),
  KEY `idx_doc_subprocess` (`subprocess_ref`),
  KEY `idx_doc_stage` (`stage_id`),
  KEY `idx_doc_task` (`task_id`),
  KEY `idx_doc_ticket` (`ticket_id`),
  KEY `idx_doc_opportunity` (`opportunity_id`),
  KEY `fk_user_doc_crt` (`created_by`),
  CONSTRAINT `fk_user_doc_cnt`
    FOREIGN KEY (`contact_id`) REFERENCES `c_mod_contacts_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_user_doc_comp`
    FOREIGN KEY (`company_id`) REFERENCES `c_mod_companies_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_user_doc_fld`
    FOREIGN KEY (`folder_id`) REFERENCES `c_mod_document_folders_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_user_doc_crt` FOREIGN KEY (`created_by`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_user_doc_own` FOREIGN KEY (`owner`) REFERENCES `c_mod_users_records` (`id`),
  CONSTRAINT `fk_user_doc_prj`
    FOREIGN KEY (`project_id`) REFERENCES `c_mod_projects_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_user_doc_prt`
    FOREIGN KEY (`partner_id`) REFERENCES `c_mod_partners_records` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_user_doc_tsk`
    FOREIGN KEY (`task_id`) REFERENCES `c_mod_project_tasks_records` (`id`) ON DELETE SET NULL,
  KEY `idx_c_mod_documents_records_shared` (`is_shared`),
  KEY `idx_doc_access_id` (`special_access`, `id`),
  KEY `idx_doc_access_created_id` (`special_access`, `created_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_document_files_records
CREATE TABLE IF NOT EXISTS `c_mod_document_files_records` (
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
  KEY `idx_doc_files_doc` (`document_id`),
  KEY `idx_doc_files_version` (`version_id`),
  CONSTRAINT `fk_user_df_doc`
    FOREIGN KEY (`document_id`) REFERENCES `c_mod_documents_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_document_versions_records
CREATE TABLE IF NOT EXISTS `c_mod_document_versions_records` (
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
  UNIQUE KEY `uk_doc_version_num` (`document_id`, `version_number`),
  KEY `idx_doc_ver_doc` (`document_id`),
  CONSTRAINT `fk_user_dv_doc`
    FOREIGN KEY (`document_id`) REFERENCES `c_mod_documents_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: c_mod_documents_records_relations
CREATE TABLE IF NOT EXISTS `c_mod_documents_records_relations` (
  `record_id` int(10) unsigned NOT NULL,
  `field_key` varchar(32) NOT NULL,
  `target_module_id` smallint(5) unsigned NOT NULL,
  `target_record_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`record_id`,`field_key`),
  KEY `idx_c_doc_rel_tgt` (`target_module_id`,`target_record_id`,`record_id`),
  KEY `idx_c_doc_rel_fld` (`field_key`,`target_module_id`,`target_record_id`,`record_id`),
  CONSTRAINT `fk_c_doc_rel_rec` FOREIGN KEY (`record_id`)
    REFERENCES `c_mod_documents_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy cleanup: drop u_ and a_ views
