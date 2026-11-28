-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Security - Federated SSO Providers, Identities & Auth States
-- Physical Multi-Tier Isolation Across All 4 Tiers (p_, h_, c_, s_)
-- ============================================================================

-- 1. Canonical SSO Identity Providers Table (Panel Control Plane + LIKE clones)
CREATE TABLE IF NOT EXISTS `p_mod_sso_providers` (
  `id`                         int(10) unsigned NOT NULL AUTO_INCREMENT,
  `tier_id`                    tinyint(3) unsigned NOT NULL DEFAULT 1 COMMENT '1=panel, 2=helpdesk, 3=crm, 4=shop',
  `slug`                       varchar(64) NOT NULL,
  `protocol`                   varchar(16) NOT NULL DEFAULT 'oidc' COMMENT 'oidc or saml2',
  `display_name`               varchar(128) NOT NULL,
  `icon_class`                 varchar(64) NOT NULL DEFAULT 'bi bi-shield-lock',
  `issuer_url`                 varchar(512) DEFAULT NULL,
  `discovery_url`              varchar(512) DEFAULT NULL,
  `authorization_endpoint`     varchar(512) DEFAULT NULL,
  `token_endpoint`             varchar(512) DEFAULT NULL,
  `userinfo_endpoint`          varchar(512) DEFAULT NULL,
  `end_session_endpoint`       varchar(512) DEFAULT NULL,
  `jwks_uri`                   varchar(512) DEFAULT NULL,
  `jwks_cache_json`            longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                               CHECK (json_valid(`jwks_cache_json`)),
  `jwks_cached_at`             datetime(6) DEFAULT NULL,
  `client_id`                  varchar(255) DEFAULT NULL,
  `client_secret_encrypted`    text DEFAULT NULL COMMENT 'AES-256-GCM encrypted client secret',
  `saml_entity_id`             varchar(512) DEFAULT NULL,
  `saml_sso_url`               varchar(512) DEFAULT NULL,
  `saml_slo_url`               varchar(512) DEFAULT NULL,
  `saml_x509_cert`             text DEFAULT NULL,
  `sp_entity_id`               varchar(512) DEFAULT NULL,
  `sp_x509_cert`               text DEFAULT NULL,
  `sp_signing_key_encrypted`   text DEFAULT NULL COMMENT 'AES-256-GCM encrypted SP private key PEM',
  `scopes_json`                longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                               CHECK (json_valid(`scopes_json`)),
  `attribute_mapping_json`     longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                               CHECK (json_valid(`attribute_mapping_json`)),
  `group_profile_mapping_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                               CHECK (json_valid(`group_profile_mapping_json`)),
  `allowed_domains_json`       longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                               CHECK (json_valid(`allowed_domains_json`)),
  `jit_enabled`                tinyint(1) NOT NULL DEFAULT 0,
  `link_policy`                varchar(24) NOT NULL DEFAULT 'verified_email',
  `mfa_policy`                 varchar(24) NOT NULL DEFAULT 'adaptive',
  `default_profile_id`         int(10) unsigned DEFAULT NULL,
  `default_access_id`          int(10) unsigned DEFAULT NULL,
  `default_structure_id`       int(10) unsigned DEFAULT NULL,
  `sort_order`                 int(10) unsigned NOT NULL DEFAULT 10,
  `special_access`             tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`                 datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at`                 datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by`                 int(10) unsigned NOT NULL DEFAULT 1,
  `owner`                      int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners`                  longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                               CHECK (json_valid(`co_owners`)),
  `shared_with` JSON DEFAULT NULL,
  `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sso_providers_slug` (`slug`),
  KEY `idx_sso_providers_active` (`special_access`, `sort_order`),
  KEY `idx_sso_providers_protocol` (`protocol`),
  KEY `idx_p_mod_sso_providers_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_sso_providers` LIKE `p_mod_sso_providers`;
CREATE TABLE IF NOT EXISTS `c_mod_sso_providers` LIKE `p_mod_sso_providers`;
CREATE TABLE IF NOT EXISTS `s_mod_sso_providers` LIKE `p_mod_sso_providers`;

-- 2. Atomic SSO Transaction State, Replay Ledger & MFA Ticket Consumption Table
CREATE TABLE IF NOT EXISTS `p_mod_sso_auth_states` (
  `id`                      bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `state_hash`              char(64) NOT NULL COMMENT 'SHA-256 hex digest of state, assertion ID, or ticket',
  `state_type`              varchar(32) NOT NULL DEFAULT 'oidc_auth'
                            COMMENT 'oidc_auth, saml_authn, saml_assertion, mfa_ticket, webauthn_challenge',
  `provider_id`             int(10) unsigned DEFAULT NULL,
  `tier_id`                 tinyint(3) unsigned NOT NULL DEFAULT 1,
  `nonce_hash`              char(64) DEFAULT NULL,
  `pkce_verifier_encrypted` text DEFAULT NULL,
  `saml_request_id`         varchar(128) DEFAULT NULL,
  `return_path`             varchar(512) DEFAULT NULL,
  `step_up_user_id`         int(10) unsigned DEFAULT NULL,
  `metadata_json`           longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                            CHECK (json_valid(`metadata_json`)),
  `special_access`          tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`              datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `expires_at`              datetime(6) NOT NULL,
  `consumed_at`             datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sso_state_hash` (`state_hash`),
  KEY `idx_sso_state_saml_req` (`saml_request_id`),
  KEY `idx_sso_state_expires` (`expires_at`),
  KEY `idx_sso_state_type_consumed` (`state_type`, `consumed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_sso_auth_states` LIKE `p_mod_sso_auth_states`;
CREATE TABLE IF NOT EXISTS `c_mod_sso_auth_states` LIKE `p_mod_sso_auth_states`;
CREATE TABLE IF NOT EXISTS `s_mod_sso_auth_states` LIKE `p_mod_sso_auth_states`;

-- 3. Federated User Identity Links (Same-Tier Foreign Keys per Tier)
CREATE TABLE IF NOT EXISTS `p_mod_user_federated_identities` (
  `id`                 bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id`            int(10) unsigned NOT NULL,
  `provider_id`        int(10) unsigned NOT NULL,
  `subject_identifier` varchar(255) NOT NULL,
  `external_email`     varchar(191) DEFAULT NULL,
  `session_index`      varchar(255) DEFAULT NULL,
  `last_amr_json`      longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                       CHECK (json_valid(`last_amr_json`)),
  `last_login_at`      datetime(6) DEFAULT NULL,
  `special_access`     tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`         datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at`         datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_p_fed_provider_sub` (`provider_id`, `subject_identifier`),
  KEY `idx_p_fed_user` (`user_id`, `special_access`),
  KEY `idx_p_fed_session_idx` (`provider_id`, `session_index`),
  CONSTRAINT `fk_p_fed_identity_user` FOREIGN KEY (`user_id`)
    REFERENCES `p_mod_users_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_p_fed_identity_provider` FOREIGN KEY (`provider_id`)
    REFERENCES `p_mod_sso_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_user_federated_identities` (
  `id`                 bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id`            int(10) unsigned NOT NULL,
  `provider_id`        int(10) unsigned NOT NULL,
  `subject_identifier` varchar(255) NOT NULL,
  `external_email`     varchar(191) DEFAULT NULL,
  `session_index`      varchar(255) DEFAULT NULL,
  `last_amr_json`      longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                       CHECK (json_valid(`last_amr_json`)),
  `last_login_at`      datetime(6) DEFAULT NULL,
  `special_access`     tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`         datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at`         datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h_fed_provider_sub` (`provider_id`, `subject_identifier`),
  KEY `idx_h_fed_user` (`user_id`, `special_access`),
  KEY `idx_h_fed_session_idx` (`provider_id`, `session_index`),
  CONSTRAINT `fk_h_fed_identity_user` FOREIGN KEY (`user_id`)
    REFERENCES `h_mod_users_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_h_fed_identity_provider` FOREIGN KEY (`provider_id`)
    REFERENCES `h_mod_sso_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_mod_user_federated_identities` (
  `id`                 bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id`            int(10) unsigned NOT NULL,
  `provider_id`        int(10) unsigned NOT NULL,
  `subject_identifier` varchar(255) NOT NULL,
  `external_email`     varchar(191) DEFAULT NULL,
  `session_index`      varchar(255) DEFAULT NULL,
  `last_amr_json`      longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                       CHECK (json_valid(`last_amr_json`)),
  `last_login_at`      datetime(6) DEFAULT NULL,
  `special_access`     tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`         datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at`         datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_c_fed_provider_sub` (`provider_id`, `subject_identifier`),
  KEY `idx_c_fed_user` (`user_id`, `special_access`),
  KEY `idx_c_fed_session_idx` (`provider_id`, `session_index`),
  CONSTRAINT `fk_c_fed_identity_user` FOREIGN KEY (`user_id`)
    REFERENCES `c_mod_users_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_c_fed_identity_provider` FOREIGN KEY (`provider_id`)
    REFERENCES `c_mod_sso_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `s_mod_user_federated_identities` (
  `id`                 bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `user_id`            int(10) unsigned NOT NULL,
  `provider_id`        int(10) unsigned NOT NULL,
  `subject_identifier` varchar(255) NOT NULL,
  `external_email`     varchar(191) DEFAULT NULL,
  `session_index`      varchar(255) DEFAULT NULL,
  `last_amr_json`      longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
                       CHECK (json_valid(`last_amr_json`)),
  `last_login_at`      datetime(6) DEFAULT NULL,
  `special_access`     tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at`         datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at`         datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_s_fed_provider_sub` (`provider_id`, `subject_identifier`),
  KEY `idx_s_fed_user` (`user_id`, `special_access`),
  KEY `idx_s_fed_session_idx` (`provider_id`, `session_index`),
  CONSTRAINT `fk_s_fed_identity_user` FOREIGN KEY (`user_id`)
    REFERENCES `s_mod_users_records` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_s_fed_identity_provider` FOREIGN KEY (`provider_id`)
    REFERENCES `s_mod_sso_providers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
