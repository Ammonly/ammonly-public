-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/UserMailboxes - Schema DDL
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_user_mailboxes_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(128) NOT NULL,
  `email` varchar(128) NOT NULL,
  `from_name` varchar(128) NOT NULL,
  `mail_server_id` int(10) unsigned NOT NULL,
  `protocol_type` varchar(32) NOT NULL DEFAULT 'imap',
  `auth_method` varchar(32) NOT NULL DEFAULT 'password',
  `oauth_integration_id` int(10) unsigned DEFAULT NULL,
  `username` varchar(128) NOT NULL,
  `password` text DEFAULT NULL,
  `oauth_access_token_encrypted` text DEFAULT NULL,
  `oauth_refresh_token_encrypted` text DEFAULT NULL,
  `oauth_token_expires_at` datetime DEFAULT NULL,
  `smtp_host` varchar(255) DEFAULT NULL,
  `smtp_port` int(10) unsigned DEFAULT 465,
  `smtp_encryption` varchar(32) DEFAULT 'ssl',
  `smtp_auth_method` varchar(32) NOT NULL DEFAULT 'login',
  `smtp_username` varchar(128) DEFAULT NULL,
  `smtp_password` text DEFAULT NULL,
  `smtp_from_email` varchar(128) DEFAULT NULL,
  `smtp_from_name` varchar(128) DEFAULT NULL,
  `smtp_reply_to_email` varchar(128) DEFAULT NULL,
  `smime_cert_pem` mediumtext DEFAULT NULL,
  `smime_private_key_encrypted` mediumtext DEFAULT NULL,
  `smime_passphrase_encrypted` text DEFAULT NULL,
  `smime_sign_default` tinyint(1) NOT NULL DEFAULT 0,
  `folder_inbox` varchar(128) NOT NULL DEFAULT 'INBOX',
  `folder_sent` varchar(128) DEFAULT NULL,
  `folder_drafts` varchar(128) DEFAULT NULL,
  `folder_trash` varchar(128) DEFAULT NULL,
  `folder_spam` varchar(128) DEFAULT NULL,
  `folder_archive` varchar(128) DEFAULT NULL,
  `signature_html` mediumtext DEFAULT NULL,
  `folder_order` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`folder_order`)),
  `cached_folders` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`cached_folders`)),
  `highest_modseq` bigint(20) unsigned DEFAULT NULL,
  `uid_next` int(10) unsigned DEFAULT NULL,
  `uid_validity` int(10) unsigned DEFAULT NULL,
  `is_shared` tinyint(1) NOT NULL DEFAULT 0,
  `is_default` tinyint(1) NOT NULL DEFAULT 0,
  `show_badge` tinyint(1) NOT NULL DEFAULT 1,
  `notify_new_mail` tinyint(1) NOT NULL DEFAULT 1,
  `sort_order` int(10) unsigned NOT NULL DEFAULT 0,
  `sync_status` varchar(32) NOT NULL DEFAULT 'ok',
  `last_sync_at` datetime(6) DEFAULT NULL,
  `status` varchar(32) NOT NULL DEFAULT 'active' COMMENT 'Mailbox status (active, inactive)',
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  `default_for_users` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`default_for_users`)),
  `shared_with` JSON DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_user_mbox_server` (`mail_server_id`),
  KEY `idx_user_mbox_email` (`email`),
  KEY `idx_user_mbox_protocol` (`protocol_type`),
  KEY `idx_user_mbox_is_shared` (`is_shared`),
  KEY `idx_user_mbox_sort` (`sort_order`),
  KEY `idx_user_mbox_sync_status` (`sync_status`),
  KEY `idx_user_mbox_status` (`status`),
  KEY `idx_user_mbox_created_by` (`created_by`),
  KEY `idx_user_mbox_owner` (`owner`),
  KEY `idx_user_mbox_special_access` (`special_access`),
  KEY `idx_user_mbox_access_owner_sort` (`special_access`,`status`,`owner`,`sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table: p_mod_user_mailboxes_records_co_owners
CREATE TABLE IF NOT EXISTS `p_mod_user_mailboxes_records_co_owners` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_id` int(10) unsigned NOT NULL,
  `owner_type` enum('user','structure') NOT NULL DEFAULT 'user',
  `user_id` int(10) unsigned DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_pmbox_co_user` (`record_id`,`owner_type`,`user_id`),
  UNIQUE KEY `uk_pmbox_co_structure` (`record_id`,`owner_type`,`structure_id`),
  KEY `idx_pmbox_co_user` (`user_id`,`record_id`),
  KEY `idx_pmbox_co_structure` (`structure_id`,`record_id`),
  CONSTRAINT `fk_panel_cmbox_co_record` FOREIGN KEY (`record_id`)
    REFERENCES `p_mod_user_mailboxes_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier User Mailboxes & Co-Owners Tables
CREATE TABLE IF NOT EXISTS `h_mod_user_mailboxes_records` LIKE `p_mod_user_mailboxes_records`;
CREATE TABLE IF NOT EXISTS `h_mod_user_mailboxes_records_co_owners` LIKE `p_mod_user_mailboxes_records_co_owners`;
CREATE TABLE IF NOT EXISTS `c_mod_user_mailboxes_records_co_owners` LIKE `p_mod_user_mailboxes_records_co_owners`;
CREATE TABLE IF NOT EXISTS `s_mod_user_mailboxes_records` LIKE `p_mod_user_mailboxes_records`;
CREATE TABLE IF NOT EXISTS `s_mod_user_mailboxes_records_co_owners` LIKE `p_mod_user_mailboxes_records_co_owners`;

-- Per-Tier S/MIME Recipient Public X.509 Certificate Store
CREATE TABLE IF NOT EXISTS `p_mod_mail_smime_certs_records` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(191) NOT NULL,
  `fingerprint` char(64) NOT NULL,
  `subject_cn` varchar(191) DEFAULT NULL,
  `cert_pem` mediumtext NOT NULL,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_smime_cert_owner_email` (`owner`, `email`),
  KEY `idx_smime_cert_email` (`email`, `special_access`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_mail_smime_certs_records` LIKE `p_mod_mail_smime_certs_records`;
CREATE TABLE IF NOT EXISTS `c_mod_mail_smime_certs_records` LIKE `p_mod_mail_smime_certs_records`;
CREATE TABLE IF NOT EXISTS `s_mod_mail_smime_certs_records` LIKE `p_mod_mail_smime_certs_records`;

