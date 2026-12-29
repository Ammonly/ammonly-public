-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_mod_mail_reputation_records` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(191) NOT NULL,
  `target_type` VARCHAR(16) NOT NULL DEFAULT 'domain' COMMENT 'domain, ip, email',
  `target_value` VARCHAR(191) NOT NULL,
  `related_target_id` INT UNSIGNED DEFAULT NULL,
  `company_id` INT UNSIGNED DEFAULT NULL,
  `tenant_scope_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=Global/Tier, >0=Helpdesk company_id scope',
  `user_trusted` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `computed_status` VARCHAR(24) NOT NULL DEFAULT 'neutral' COMMENT 'trusted, neutral, untrusted',
  `admin_override` VARCHAR(32) NOT NULL DEFAULT 'none'
    COMMENT 'none, timestamped_trusted, permanent_trusted, force_blocked',
  `effective_status` VARCHAR(24) NOT NULL DEFAULT 'neutral' COMMENT 'trusted, neutral, untrusted, blocked',
  `override_approved_at` DATETIME DEFAULT NULL,
  `override_approved_by` INT UNSIGNED DEFAULT NULL,
  `override_reason` TEXT DEFAULT NULL,
  `incidents_window_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_incident_at` DATETIME DEFAULT NULL,
  `last_incident_summary` TEXT DEFAULT NULL,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Blocked, 1=Available, 2=Archived, 3=Deleted',
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
  `owner` INT UNSIGNED NOT NULL DEFAULT 1,
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_mrep_scope_type_val` (`tenant_scope_id`, `target_type`, `target_value`),
  KEY `idx_mrep_effective_status` (`special_access`, `effective_status`),
  KEY `idx_mrep_company_status` (`company_id`, `special_access`, `effective_status`),
  KEY `idx_mrep_related_target` (`related_target_id`),
  KEY `idx_mrep_owner` (`owner`),
  KEY `idx_mrep_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_mod_mail_reputation_records` LIKE `t1_mod_mail_reputation_records`;

CREATE TABLE IF NOT EXISTS `t3_mod_mail_reputation_records` LIKE `t1_mod_mail_reputation_records`;

CREATE TABLE IF NOT EXISTS `t1_security_threat_feed_domains` (
  `domain_hash` CHAR(64) NOT NULL,
  `domain` VARCHAR(255) NOT NULL,
  `reversed_domain` VARCHAR(255) NOT NULL,
  `feed_source` VARCHAR(32) NOT NULL DEFAULT 'cert_pl',
  `synced_batch_id` VARCHAR(32) NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`domain_hash`),
  KEY `idx_threat_feed_rev_domain` (`feed_source`, `reversed_domain`),
  KEY `idx_threat_feed_batch` (`feed_source`, `synced_batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
