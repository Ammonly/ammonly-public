-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: BrowserExtension - Paired User Browser Extensions (CRM Tier 3)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `c_mod_browser_extension_pairings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL COMMENT 'Owner CRM user reference',
    `pairing_id` VARCHAR(64) NOT NULL COMMENT 'Public opaque pairing identifier (bext_*)',
    `device_label` VARCHAR(128) NOT NULL COMMENT 'Display label (e.g. Office Chrome, MacBook Brave)',
    `key_hint` VARCHAR(32) NOT NULL COMMENT 'Masked key fingerprint (e.g. AMMX-4A9F...82C1)',
    `encrypted_hmac_key` TEXT NOT NULL COMMENT 'HKDF K_mac encrypted via AesGcmEncryptionService with AAD',
    `last_handshake_at` DATETIME(6) DEFAULT NULL COMMENT 'Last verified mutual HMAC handshake timestamp',
    `imported_contacts_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cumulative imported contacts counter',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Blocked, 1=Available, 2=Archived, 3=Deleted',
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `owner` INT UNSIGNED NOT NULL DEFAULT 1,
    `co_owners` JSON DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_bext_pairings_pairing_id` (`pairing_id`),
    KEY `idx_bext_pairings_user_access` (`user_id`, `special_access`, `id`),
    KEY `idx_bext_pairings_owner` (`owner`),
    KEY `idx_bext_pairings_created_by` (`created_by`),
    KEY `idx_c_mod_browser_extension_pairings_shared` (`is_shared`),
    CONSTRAINT `fk_bext_pairings_user` FOREIGN KEY (`user_id`) REFERENCES `c_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_browser_extension_pairings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT UNSIGNED NOT NULL COMMENT 'Owner Helpdesk user reference',
    `pairing_id` VARCHAR(64) NOT NULL COMMENT 'Public opaque pairing identifier (bext_*)',
    `device_label` VARCHAR(128) NOT NULL COMMENT 'Display label (e.g. Support Firefox, Agent Chrome)',
    `key_hint` VARCHAR(32) NOT NULL COMMENT 'Masked key fingerprint (e.g. AMMX-4A9F...82C1)',
    `encrypted_hmac_key` TEXT NOT NULL COMMENT 'HKDF K_mac encrypted via AesGcmEncryptionService with AAD',
    `last_handshake_at` DATETIME(6) DEFAULT NULL COMMENT 'Last verified mutual HMAC handshake timestamp',
    `imported_contacts_count` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cumulative imported items counter',
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Blocked, 1=Available, 2=Archived, 3=Deleted',
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    `created_by` INT UNSIGNED NOT NULL DEFAULT 1,
    `owner` INT UNSIGNED NOT NULL DEFAULT 1,
    `co_owners` JSON DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_h_bext_pairings_pairing_id` (`pairing_id`),
    KEY `idx_h_bext_pairings_user_access` (`user_id`, `special_access`, `id`),
    KEY `idx_h_bext_pairings_owner` (`owner`),
    KEY `idx_h_bext_pairings_created_by` (`created_by`),
    KEY `idx_h_mod_browser_extension_pairings_shared` (`is_shared`),
    CONSTRAINT `fk_h_bext_pairings_user` FOREIGN KEY (`user_id`)
        REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
