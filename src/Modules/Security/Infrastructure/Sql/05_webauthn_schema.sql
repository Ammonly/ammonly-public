-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Security - FIDO2 / WebAuthn Hardware Passkey Credentials
-- Physical Multi-Tier Isolation Across All 4 Tiers (p_, h_, c_, s_)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_user_webauthn_credentials` (
  `id`              int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id`         int(10) unsigned NOT NULL,
  `credential_id`   varchar(255) NOT NULL COMMENT 'Base64URL-encoded WebAuthn credential ID',
  `public_key_pem`  text NOT NULL COMMENT 'SubjectPublicKeyInfo PEM public key',
  `algorithm`       int(11) NOT NULL DEFAULT -7 COMMENT 'COSE algorithm (-7=ES256, -257=RS256)',
  `sign_count`      int(10) unsigned NOT NULL DEFAULT 0,
  `aaguid`          varchar(64) DEFAULT NULL,
  `device_name`     varchar(128) NOT NULL DEFAULT 'Security Key',
  `transports_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                    CHECK (json_valid(`transports_json`)),
  `special_access`  tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '1=Available, 0=Revoked/Hidden',
  `created_at`      datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `last_used_at`    datetime(6) DEFAULT NULL,
  `revoked_at`      datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_p_webauthn_cred_id` (`credential_id`),
  KEY `idx_p_webauthn_user` (`user_id`, `special_access`),
  CONSTRAINT `fk_p_webauthn_user` FOREIGN KEY (`user_id`)
    REFERENCES `p_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_user_webauthn_credentials` (
  `id`              int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id`         int(10) unsigned NOT NULL,
  `credential_id`   varchar(255) NOT NULL,
  `public_key_pem`  text NOT NULL,
  `algorithm`       int(11) NOT NULL DEFAULT -7,
  `sign_count`      int(10) unsigned NOT NULL DEFAULT 0,
  `aaguid`          varchar(64) DEFAULT NULL,
  `device_name`     varchar(128) NOT NULL DEFAULT 'Security Key',
  `transports_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                    CHECK (json_valid(`transports_json`)),
  `special_access`  tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`      datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `last_used_at`    datetime(6) DEFAULT NULL,
  `revoked_at`      datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_webauthn_cred_id` (`credential_id`),
  KEY `idx_h_webauthn_user` (`user_id`, `special_access`),
  CONSTRAINT `fk_h_webauthn_user` FOREIGN KEY (`user_id`)
    REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_user_webauthn_credentials` (
  `id`              int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id`         int(10) unsigned NOT NULL,
  `credential_id`   varchar(255) NOT NULL,
  `public_key_pem`  text NOT NULL,
  `algorithm`       int(11) NOT NULL DEFAULT -7,
  `sign_count`      int(10) unsigned NOT NULL DEFAULT 0,
  `aaguid`          varchar(64) DEFAULT NULL,
  `device_name`     varchar(128) NOT NULL DEFAULT 'Security Key',
  `transports_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                    CHECK (json_valid(`transports_json`)),
  `special_access`  tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`      datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `last_used_at`    datetime(6) DEFAULT NULL,
  `revoked_at`      datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_webauthn_cred_id` (`credential_id`),
  KEY `idx_c_webauthn_user` (`user_id`, `special_access`),
  CONSTRAINT `fk_c_webauthn_user` FOREIGN KEY (`user_id`)
    REFERENCES `c_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_user_webauthn_credentials` (
  `id`              int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id`         int(10) unsigned NOT NULL,
  `credential_id`   varchar(255) NOT NULL,
  `public_key_pem`  text NOT NULL,
  `algorithm`       int(11) NOT NULL DEFAULT -7,
  `sign_count`      int(10) unsigned NOT NULL DEFAULT 0,
  `aaguid`          varchar(64) DEFAULT NULL,
  `device_name`     varchar(128) NOT NULL DEFAULT 'Security Key',
  `transports_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                    CHECK (json_valid(`transports_json`)),
  `special_access`  tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`      datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `last_used_at`    datetime(6) DEFAULT NULL,
  `revoked_at`      datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_s_webauthn_cred_id` (`credential_id`),
  KEY `idx_s_webauthn_user` (`user_id`, `special_access`),
  CONSTRAINT `fk_s_webauthn_user` FOREIGN KEY (`user_id`)
    REFERENCES `s_mod_users_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
