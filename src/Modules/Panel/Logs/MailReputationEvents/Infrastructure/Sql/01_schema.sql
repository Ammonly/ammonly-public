-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_logs_mail_reputation_records` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reputation_id` INT UNSIGNED NOT NULL,
  `company_id` INT UNSIGNED DEFAULT NULL,
  `event_type` VARCHAR(40) NOT NULL
    COMMENT 'user_trust_added, user_trust_revoked, rbl_hit, cert_pl_hit, url_threat, spf_dmarc_fail, admin_override',
  `severity` VARCHAR(16) NOT NULL DEFAULT 'info' COMMENT 'info, notice, warning, high, critical',
  `summary` VARCHAR(255) NOT NULL,
  `actor_user_id` INT UNSIGNED NOT NULL DEFAULT 1,
  `mailbox_id` INT UNSIGNED DEFAULT NULL,
  `source_email` VARCHAR(191) DEFAULT NULL,
  `message_uid` VARCHAR(64) DEFAULT NULL,
  `details_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`details_json`)),
  `occurred_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
  `owner` INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_mrepe_rep_occurred` (`reputation_id`, `special_access`, `occurred_at` DESC),
  KEY `idx_mrepe_type_occurred` (`event_type`, `occurred_at` DESC),
  KEY `idx_mrepe_company` (`company_id`, `occurred_at` DESC),
  KEY `idx_mrepe_actor` (`actor_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_logs_mail_reputation_records` LIKE `t1_logs_mail_reputation_records`;

CREATE TABLE IF NOT EXISTS `t3_logs_mail_reputation_records` LIKE `t1_logs_mail_reputation_records`;
