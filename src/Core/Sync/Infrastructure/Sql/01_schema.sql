-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Core Schema: On-Demand Tier Ephemeral Leases & Capability Share Grants
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_ephemeral_leases` (
    `id`               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `lease_uuid`       CHAR(36)         NOT NULL,
    `principal_type`   VARCHAR(24)      NOT NULL DEFAULT 'authenticated_session'
        COMMENT 'authenticated_session, dedicated_link',
    `actor_id`         INT UNSIGNED     NULL DEFAULT NULL,
    `grant_selector`   VARCHAR(32)      NULL DEFAULT NULL,
    `grant_kind`       VARCHAR(32)      NULL DEFAULT NULL
        COMMENT 'quote_sign, document_access, shared_form, order_tracking, newsletter_manage',
    `session_id_hash`  CHAR(64)         NOT NULL,
    `auth_log_id`      BIGINT UNSIGNED  NULL DEFAULT NULL,
    `status`           VARCHAR(16)      NOT NULL DEFAULT 'pending'
        COMMENT 'pending, ready, denied, expired, evicted',
    `denial_reason`    VARCHAR(64)      NULL DEFAULT NULL,
    `hydrated_at`      DATETIME(6)      NULL DEFAULT NULL,
    `expires_at`       DATETIME(6)      NOT NULL,
    `special_access`   TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at`       DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`       DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_core_ephem_lease_uuid` (`lease_uuid`),
    KEY `idx_core_ephem_lease_sess` (`special_access`, `session_id_hash`, `status`, `expires_at`),
    KEY `idx_core_ephem_lease_actor` (`special_access`, `principal_type`, `actor_id`, `status`, `expires_at`),
    KEY `idx_core_ephem_lease_grant` (`special_access`, `grant_selector`, `status`, `expires_at`),
    KEY `idx_core_ephem_lease_exp` (`status`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_ephemeral_leases` LIKE `p_core_ephemeral_leases`;
CREATE TABLE IF NOT EXISTS `c_core_ephemeral_leases` LIKE `p_core_ephemeral_leases`;
CREATE TABLE IF NOT EXISTS `s_core_ephemeral_leases` LIKE `p_core_ephemeral_leases`;

CREATE TABLE IF NOT EXISTS `p_core_ephemeral_lease_records` (
    `lease_uuid`   CHAR(36)        NOT NULL,
    `module_name`  VARCHAR(64)     NOT NULL,
    `record_id`    BIGINT UNSIGNED NOT NULL,
    `expires_at`   DATETIME(6)     NOT NULL,
    `created_at`   DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`lease_uuid`, `module_name`, `record_id`),
    KEY `idx_core_ephem_lrec_mod_rec` (`module_name`, `record_id`, `expires_at`),
    KEY `idx_core_ephem_lrec_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_ephemeral_lease_records` LIKE `p_core_ephemeral_lease_records`;
CREATE TABLE IF NOT EXISTS `c_core_ephemeral_lease_records` LIKE `p_core_ephemeral_lease_records`;
CREATE TABLE IF NOT EXISTS `s_core_ephemeral_lease_records` LIKE `p_core_ephemeral_lease_records`;

CREATE TABLE IF NOT EXISTS `p_core_ephemeral_share_grants` (
    `id`                        BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `grant_uuid`                CHAR(36)          NOT NULL,
    `grant_selector`            VARCHAR(32)       NOT NULL,
    `token_verifier_hash`       CHAR(64)          NOT NULL,
    `requires_password`         TINYINT(1)        NOT NULL DEFAULT 0,
    `password_argon2_hash`      VARCHAR(255)      NULL DEFAULT NULL,
    `failed_password_attempts`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `locked_until`              DATETIME(6)       NULL DEFAULT NULL,
    `grant_kind`                VARCHAR(32)       NOT NULL
        COMMENT 'quote_sign, document_access, shared_form, order_tracking, newsletter_manage',
    `target_tier`               VARCHAR(32)       NOT NULL DEFAULT 'shop',
    `target_module`             VARCHAR(64)       NOT NULL,
    `target_record_id`          BIGINT UNSIGNED   NOT NULL,
    `resource_payload_json`     LONGTEXT          NULL DEFAULT NULL
        CHECK (`resource_payload_json` IS NULL OR json_valid(`resource_payload_json`)),
    `allowed_actions_json`      JSON              NOT NULL,
    `max_uses`                  INT UNSIGNED      NULL DEFAULT NULL,
    `used_count`                INT UNSIGNED      NOT NULL DEFAULT 0,
    `lease_ttl_seconds`         INT UNSIGNED      NOT NULL DEFAULT 900,
    `expires_at`                DATETIME(6)       NOT NULL,
    `revoked_at`                DATETIME(6)       NULL DEFAULT NULL,
    `special_access`            TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    `created_by`                INT UNSIGNED      NOT NULL DEFAULT 1,
    `owner`                     INT UNSIGNED      NOT NULL DEFAULT 1,
    `created_at`                DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`                DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_core_share_grant_uuid` (`grant_uuid`),
    UNIQUE KEY `uk_core_share_grant_selector` (`grant_selector`),
    KEY `idx_core_share_grant_target` (`special_access`, `target_module`, `target_record_id`, `expires_at`),
    KEY `idx_core_share_grant_exp` (`special_access`, `expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_ephemeral_share_grants` LIKE `p_core_ephemeral_share_grants`;
CREATE TABLE IF NOT EXISTS `c_core_ephemeral_share_grants` LIKE `p_core_ephemeral_share_grants`;
CREATE TABLE IF NOT EXISTS `s_core_ephemeral_share_grants` LIKE `p_core_ephemeral_share_grants`;

CREATE TABLE IF NOT EXISTS `p_mod_ephemeral_shared_resources_records` (
    `id`                    BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `resource_uuid`         CHAR(36)            NOT NULL,
    `grant_selector`        VARCHAR(32)         NOT NULL,
    `grant_kind`            VARCHAR(32)         NOT NULL,
    `source_tier`           VARCHAR(32)         NOT NULL DEFAULT 'crm',
    `source_module`         VARCHAR(64)         NOT NULL,
    `source_record_id`      BIGINT UNSIGNED     NOT NULL,
    `title`                 VARCHAR(255)        NOT NULL DEFAULT '',
    `mime_type`             VARCHAR(128)        NULL DEFAULT NULL,
    `file_name`             VARCHAR(255)        NULL DEFAULT NULL,
    `file_size_bytes`       BIGINT UNSIGNED     NULL DEFAULT NULL,
    `vault_relative_path`   VARCHAR(512)        NULL DEFAULT NULL,
    `content_json`          LONGTEXT            NOT NULL CHECK (json_valid(`content_json`)),
    `allowed_actions_json`  JSON                NOT NULL,
    `is_ephemeral`          TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    `ephemeral_expires_at`  DATETIME            NULL DEFAULT NULL,
    `special_access`        TINYINT UNSIGNED    NOT NULL DEFAULT 1,
    `created_at`            DATETIME(6)         NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`            DATETIME(6)         NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ephem_shared_res_uuid` (`resource_uuid`),
    UNIQUE KEY `uk_ephem_shared_res_sel` (`grant_selector`),
    KEY `idx_ephem_shared_res_exp` (`is_ephemeral`, `ephemeral_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_ephemeral_shared_resources_records`
    LIKE `p_mod_ephemeral_shared_resources_records`;
CREATE TABLE IF NOT EXISTS `c_mod_ephemeral_shared_resources_records`
    LIKE `p_mod_ephemeral_shared_resources_records`;
CREATE TABLE IF NOT EXISTS `s_mod_ephemeral_shared_resources_records`
    LIKE `p_mod_ephemeral_shared_resources_records`;

CREATE TABLE IF NOT EXISTS `p_mod_ephemeral_form_submissions_records` (
    `id`                    BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT,
    `submission_uuid`       CHAR(36)            NOT NULL,
    `event_uuid`            CHAR(36)            NULL DEFAULT NULL,
    `grant_selector`        VARCHAR(32)         NOT NULL,
    `grant_kind`            VARCHAR(32)         NOT NULL DEFAULT 'shared_form',
    `target_module`         VARCHAR(64)         NOT NULL DEFAULT 'forms',
    `target_record_id`      BIGINT UNSIGNED     NOT NULL DEFAULT 0,
    `action_name`           VARCHAR(32)         NOT NULL DEFAULT 'submit_form'
        COMMENT 'submit_form, sign_quote, acknowledge_document',
    `submitted_by_name`     VARCHAR(191)        NULL DEFAULT NULL,
    `answers_json`          LONGTEXT            NOT NULL CHECK (json_valid(`answers_json`)),
    `is_ephemeral`          TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    `ephemeral_expires_at`  DATETIME            NULL DEFAULT NULL,
    `special_access`        TINYINT UNSIGNED    NOT NULL DEFAULT 1,
    `created_at`            DATETIME(6)         NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`            DATETIME(6)         NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ephem_form_sub_uuid` (`submission_uuid`),
    KEY `idx_ephem_form_sub_grant` (`grant_selector`, `special_access`),
    KEY `idx_ephem_form_sub_exp` (`is_ephemeral`, `ephemeral_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_ephemeral_form_submissions_records`
    LIKE `p_mod_ephemeral_form_submissions_records`;
CREATE TABLE IF NOT EXISTS `c_mod_ephemeral_form_submissions_records`
    LIKE `p_mod_ephemeral_form_submissions_records`;
CREATE TABLE IF NOT EXISTS `s_mod_ephemeral_form_submissions_records`
    LIKE `p_mod_ephemeral_form_submissions_records`;
