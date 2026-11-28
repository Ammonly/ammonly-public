-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Core Schema: Unauthenticated Guest Activity Audit Logs (4 Tiers)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_logs_audit_guest_records` (
    `id`              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
    `session_hash`    CHAR(64)          NULL DEFAULT NULL COMMENT 'SHA-256 visitor/session correlation hash',
    `request_path`    VARCHAR(255)      NOT NULL,
    `http_method`     VARCHAR(10)       NOT NULL DEFAULT 'GET',
    `module_name`     VARCHAR(64)       NULL DEFAULT NULL,
    `record_id`       BIGINT UNSIGNED   NULL DEFAULT NULL,
    `event_category`  VARCHAR(32)       NOT NULL DEFAULT 'page_view'
        COMMENT 'page_view, product_view, category_view, kb_view, search, cart_action, auth_page, public_form',
    `search_query`    VARCHAR(191)      NULL DEFAULT NULL,
    `referrer_url`    VARCHAR(512)      NULL DEFAULT NULL,
    `referrer_host`   VARCHAR(128)      NULL DEFAULT NULL,
    `utm_source`      VARCHAR(64)       NULL DEFAULT NULL,
    `utm_medium`      VARCHAR(64)       NULL DEFAULT NULL,
    `utm_campaign`    VARCHAR(64)       NULL DEFAULT NULL,
    `status_code`     SMALLINT UNSIGNED NOT NULL DEFAULT 200,
    `duration_ms`     INT UNSIGNED      NOT NULL DEFAULT 0,
    `ip_address`      VARCHAR(45)       NULL DEFAULT NULL,
    `device_type`     VARCHAR(16)       NOT NULL DEFAULT 'unknown',
    `browser_family`  VARCHAR(32)       NOT NULL DEFAULT 'Other',
    `os_family`       VARCHAR(32)       NOT NULL DEFAULT 'Other',
    `accept_language` VARCHAR(16)       NULL DEFAULT NULL,
    `country_code`    CHAR(2)           NULL DEFAULT NULL,
    `is_bot`          TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `special_access`  TINYINT UNSIGNED  NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`      DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    KEY `idx_guest_audit_access_created` (`special_access`, `created_at` DESC),
    KEY `idx_guest_audit_access_cat_created` (`special_access`, `event_category`, `created_at` DESC),
    KEY `idx_guest_audit_access_path_created` (`special_access`, `request_path`, `created_at` DESC),
    KEY `idx_guest_audit_access_sess_created` (`special_access`, `session_hash`, `created_at` DESC),
    KEY `idx_guest_audit_access_bot_created` (`special_access`, `is_bot`, `created_at` DESC),
    KEY `idx_guest_audit_backfill_geo` (`country_code`, `ip_address`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_logs_audit_guest_records` LIKE `p_logs_audit_guest_records`;
CREATE TABLE IF NOT EXISTS `c_logs_audit_guest_records` LIKE `p_logs_audit_guest_records`;
CREATE TABLE IF NOT EXISTS `s_logs_audit_guest_records` LIKE `p_logs_audit_guest_records`;
