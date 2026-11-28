-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Logs - Universal Schema (User Authentication Logs)
-- Centralized Single Table with Actor Tier Differentiation
-- ============================================================================

-- Table Structure: p_logs_user_auth_records
CREATE TABLE IF NOT EXISTS `p_logs_user_auth_records` (
    `id`               BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `user_id`          INT UNSIGNED      NULL DEFAULT NULL,
    `actor_tier_id`    TINYINT UNSIGNED  NOT NULL DEFAULT 1 COMMENT '1=panel, 2=helpdesk, 3=crm, 4=shop',
    `user_type`        VARCHAR(32)       NOT NULL DEFAULT 'administrator',
    `event_type`       VARCHAR(24)       NOT NULL DEFAULT 'login'
        COMMENT 'login, logout, sso_login, webauthn_login, impersonation_start, impersonation_stop, password_reset',
    `auth_method`      VARCHAR(24)       NOT NULL DEFAULT 'password'
        COMMENT 'password, sso_oidc, sso_saml, webauthn, impersonation, recovery_code',
    `mfa_used`         TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `session_hash`     CHAR(64)          NULL DEFAULT NULL COMMENT 'SHA-256 hash of session identifier',
    `status`           TINYINT(1)        NOT NULL,
    `failure_reason`   TINYINT UNSIGNED  NOT NULL DEFAULT 9,
    `login_identifier` VARCHAR(128)      NULL DEFAULT NULL,
    `ip_address`       VARCHAR(45)       NOT NULL,
    `user_agent`       VARCHAR(512)      NULL DEFAULT NULL,
    `device_type`      VARCHAR(16)       NOT NULL DEFAULT 'unknown',
    `browser_family`   VARCHAR(32)       NOT NULL DEFAULT 'Other',
    `os_family`        VARCHAR(32)       NOT NULL DEFAULT 'Other',
    `accept_language`  VARCHAR(16)       NULL DEFAULT NULL,
    `country_code`     CHAR(2)           NULL DEFAULT NULL,
    `auth_duration_ms` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `http_protocol`    VARCHAR(16)       NULL DEFAULT NULL,
    `request_id`       VARCHAR(64)       NULL DEFAULT NULL,
    `special_access`   TINYINT UNSIGNED  NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`       DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    KEY `idx_logs_user_auth_user_id`        (`user_id`),
    KEY `idx_logs_user_auth_actor_tier`     (`actor_tier_id`, `user_id`, `created_at` DESC),
    KEY `idx_logs_user_auth_type_user`      (`user_type`, `user_id`),
    KEY `idx_logs_user_auth_status`         (`status`),
    KEY `idx_logs_user_auth_status_created` (`status`, `created_at` DESC),
    KEY `idx_logs_auth_access_event_created`(`special_access`, `event_type`, `status`, `created_at` DESC),
    KEY `idx_logs_auth_access_dev_created`  (`special_access`, `device_type`, `created_at` DESC),
    KEY `idx_logs_auth_access_ctry_created` (`special_access`, `country_code`, `created_at` DESC),
    KEY `idx_logs_auth_backfill_geo`        (`country_code`, `ip_address`),
    KEY `idx_logs_auth_session_hash`        (`session_hash`),
    KEY `idx_logs_user_auth_reason`         (`failure_reason`),
    KEY `idx_logs_user_auth_ident_created`  (`login_identifier`, `status`, `created_at` DESC),
    KEY `idx_logs_user_auth_ip_created`     (`ip_address`, `status`, `created_at` DESC),
    KEY `idx_logs_user_auth_ip`             (`ip_address`),
    KEY `idx_logs_user_auth_request_id`     (`request_id`),
    KEY `idx_logs_user_auth_special_access` (`special_access`),
    KEY `idx_logs_user_auth_created_at`     (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Physical Tables for Auth Logs
CREATE TABLE IF NOT EXISTS `h_logs_user_auth_records` LIKE `p_logs_user_auth_records`;
CREATE TABLE IF NOT EXISTS `c_logs_user_auth_records` LIKE `p_logs_user_auth_records`;
CREATE TABLE IF NOT EXISTS `s_logs_user_auth_records` LIKE `p_logs_user_auth_records`;
