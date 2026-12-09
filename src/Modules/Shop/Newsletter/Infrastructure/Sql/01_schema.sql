-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Newsletter - Independent Storefront Entities Schema
-- Table prefix: s_ (zero dependencies on CRM c_ tables)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `s_mod_newsletter_subscriptions` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(191) NOT NULL,
  `first_name` varchar(64) NOT NULL DEFAULT '',
  `last_name` varchar(64) DEFAULT NULL,
  `categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`categories`)),
  `pending_categories` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`pending_categories`)),
  `category_states_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`category_states_json`)),
  `status` varchar(32) NOT NULL DEFAULT 'pending_confirmation',
  `source` varchar(64) NOT NULL DEFAULT 'shop_footer',
  `language_code` varchar(12) NOT NULL DEFAULT 'en',
  `consent_version` varchar(32) DEFAULT NULL,
  `subscribed_at` datetime(6) DEFAULT NULL,
  `confirmed_at` datetime(6) DEFAULT NULL,
  `unsubscribed_at` datetime(6) DEFAULT NULL,
  `last_verification_sent_at` datetime(6) DEFAULT NULL,
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1
    COMMENT '0=Blocked, 1=Available, 2=Archived, 3=Deleted',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_s_newsletter_email` (`email`),
  KEY `idx_s_newsletter_status_updated` (`special_access`, `status`, `updated_at`),
  KEY `idx_s_newsletter_updated_at` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_newsletter_tokens` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subscription_id` int(10) unsigned NOT NULL,
  `purpose` varchar(32) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `categories_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
    CHECK (json_valid(`categories_json`)),
  `metadata_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (`metadata_json` is null or json_valid(`metadata_json`)),
  `expires_at` datetime(6) NOT NULL,
  `used_at` datetime(6) DEFAULT NULL,
  `revoked_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_s_newsletter_token_hash` (`token_hash`),
  KEY `idx_s_newsletter_token_sub` (`subscription_id`, `purpose`, `used_at`, `revoked_at`),
  KEY `idx_s_newsletter_token_exp` (`expires_at`),
  CONSTRAINT `fk_s_newsletter_token_sub` FOREIGN KEY (`subscription_id`)
    REFERENCES `s_mod_newsletter_subscriptions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_newsletter_consent_logs` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `subscription_id` int(10) unsigned DEFAULT NULL,
  `email_hash` char(64) NOT NULL,
  `category_code` varchar(64) NOT NULL,
  `action` varchar(32) NOT NULL,
  `source` varchar(64) NOT NULL DEFAULT 'shop',
  `consent_label_snapshot` varchar(255) DEFAULT NULL,
  `consent_version` varchar(32) DEFAULT NULL,
  `ip_hash` char(64) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`id`),
  KEY `idx_s_newsletter_consent_sub` (`subscription_id`, `created_at`),
  KEY `idx_s_newsletter_consent_email` (`email_hash`, `created_at`),
  CONSTRAINT `fk_s_newsletter_consent_sub` FOREIGN KEY (`subscription_id`)
    REFERENCES `s_mod_newsletter_subscriptions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
