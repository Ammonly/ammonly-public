-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Logs - Schema (API Telemetry Request & Detail Logs)
-- ============================================================================

-- Table Structure: p_logs_api_requests_records
CREATE TABLE IF NOT EXISTS `p_logs_api_requests_records` (
    `id`                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_id`         VARCHAR(64) NOT NULL,
    `user_instance_id` INT UNSIGNED NULL DEFAULT NULL,
    `user_id`            INT UNSIGNED NULL DEFAULT NULL,
    `api_key_id`         INT UNSIGNED NULL DEFAULT NULL,
    `http_method`        VARCHAR(10) NOT NULL,
    `route_pattern`      VARCHAR(191) NOT NULL,
    `request_uri`        VARCHAR(500) NOT NULL,
    `status_code`        SMALLINT NOT NULL,
    `duration_ms`        DECIMAL(10,3) NOT NULL DEFAULT 0.000,
    `memory_peak_bytes`  INT UNSIGNED NOT NULL DEFAULT 0,
    `response_bytes`     INT UNSIGNED NOT NULL DEFAULT 0,
    `ip_address`         VARCHAR(45) NOT NULL,
    `user_agent`         VARCHAR(255) NOT NULL DEFAULT '',
    `log_level`          ENUM('info', 'warning', 'error', 'critical') NOT NULL DEFAULT 'info',
    `is_slow`            TINYINT(1) NOT NULL DEFAULT 0,
    `is_error`           TINYINT(1) NOT NULL DEFAULT 0,
    `is_aborted`         TINYINT(1) NOT NULL DEFAULT 0,
    `has_payload_dump`   TINYINT(1) NOT NULL DEFAULT 0,
    `special_access`     TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden/System, 1=Available, 2=Archived',
    `tier_id`            TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=Panel, 2=Helpdesk, 3=CRM, 4=Shop',
    `actor_tier_id`      TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=Panel, 2=Helpdesk, 3=CRM, 4=Shop',
    `api_plane`          VARCHAR(16) NOT NULL DEFAULT 'user' COMMENT 'system, user, guest',
    `method_code`        VARCHAR(96) NOT NULL DEFAULT '',
    `decision`           VARCHAR(32) NOT NULL DEFAULT 'allowed',
    `created_at`         DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `owner` INT(11) UNSIGNED DEFAULT NULL,
    `co_owners` JSON DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_api_req_id`             (`request_id`),
    KEY `idx_api_req_tier`           (`tier_id`, `created_at`),
    KEY `idx_api_req_plane_created`  (`special_access`, `api_plane`, `created_at`),
    KEY `idx_api_req_created_at`     (`created_at`),
    KEY `idx_api_req_special_access` (`special_access`),
    KEY `idx_api_req_is_slow`        (`is_slow`, `created_at`),
    KEY `idx_api_req_is_error`       (`is_error`, `created_at`),
    KEY `idx_api_req_status`         (`status_code`, `created_at`),
    KEY `idx_p_logs_api_requests_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Physical Tables for API Request Logs
CREATE TABLE IF NOT EXISTS `h_logs_api_requests_records` LIKE `p_logs_api_requests_records`;
CREATE TABLE IF NOT EXISTS `c_logs_api_requests_records` LIKE `p_logs_api_requests_records`;
CREATE TABLE IF NOT EXISTS `s_logs_api_requests_records` LIKE `p_logs_api_requests_records`;

-- Table Structure: p_logs_api_details_records
CREATE TABLE IF NOT EXISTS `p_logs_api_details_records` (
    `id`                BIGINT UNSIGNED NOT NULL,
    `request_id`        VARCHAR(64) NOT NULL,
    `request_headers`   MEDIUMTEXT NULL DEFAULT NULL,
    `request_payload`   MEDIUMTEXT NULL DEFAULT NULL,
    `response_headers`  MEDIUMTEXT NULL DEFAULT NULL,
    `response_payload`  MEDIUMTEXT NULL DEFAULT NULL,
    `exception_class`   VARCHAR(191) NULL DEFAULT NULL,
    `exception_message` TEXT NULL DEFAULT NULL,
    `exception_trace`   MEDIUMTEXT NULL DEFAULT NULL,
    `created_at`        DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (`id`),
    KEY `idx_api_det_req_id` (`request_id`),
    CONSTRAINT `fk_api_det_request` FOREIGN KEY (`id`)
        REFERENCES `p_logs_api_requests_records` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Physical Tables for API Detail Logs
CREATE TABLE IF NOT EXISTS `h_logs_api_details_records` LIKE `p_logs_api_details_records`;
CREATE TABLE IF NOT EXISTS `c_logs_api_details_records` LIKE `p_logs_api_details_records`;
CREATE TABLE IF NOT EXISTS `s_logs_api_details_records` LIKE `p_logs_api_details_records`;
