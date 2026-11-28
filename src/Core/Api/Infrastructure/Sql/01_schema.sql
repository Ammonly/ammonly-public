-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Table Structure: p_core_api_methods & p_core_tier_api_methods (3-Plane Catalog)
-- Description: Canonical registry of compiled REST API methods (system / user / guest),
--              4-pillar CBAC bindings, field projections, and per-tier Sync Outbox/Inbox
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_api_methods` (
    `id`                    INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    `method_code`           VARCHAR(96)       NOT NULL,
    `api_plane`             VARCHAR(16)       NOT NULL DEFAULT 'user' COMMENT 'system, user, guest',
    `module_name`           VARCHAR(64)       NOT NULL,
    `http_method`           VARCHAR(8)        NOT NULL,
    `route_pattern`         VARCHAR(191)      NOT NULL,
    `required_scope`        VARCHAR(64)       NOT NULL DEFAULT '',
    `access_level`          VARCHAR(16)       NOT NULL DEFAULT 'authenticated',
    `capability_type`       VARCHAR(24)       NOT NULL DEFAULT 'view',
    `capability_key`        VARCHAR(96)       NOT NULL DEFAULT '',
    `fields_read_json`      JSON              NULL DEFAULT NULL,
    `fields_write_json`     JSON              NULL DEFAULT NULL,
    `requires_idempotency`  TINYINT(1)        NOT NULL DEFAULT 0,
    `requires_step_up_sudo` TINYINT(1)        NOT NULL DEFAULT 0,
    `is_module_scoped`      TINYINT(1)        NOT NULL DEFAULT 0,
    `is_panel_only`         TINYINT(1)        NOT NULL DEFAULT 0,
    `is_deprecated`         TINYINT(1)        NOT NULL DEFAULT 0,
    `special_access`        TINYINT UNSIGNED  NOT NULL DEFAULT 1 COMMENT '0=Disabled, 1=Available, 2=Archived',
    `created_at`            DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_api_method_code` (`method_code`),
    UNIQUE KEY `uk_api_method_route` (`http_method`, `route_pattern`),
    KEY `idx_api_method_plane_module` (`special_access`, `api_plane`, `module_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `p_core_tier_api_methods` (
    `tier_id`               TINYINT UNSIGNED  NOT NULL,
    `api_method_id`         INT UNSIGNED      NOT NULL,
    `is_enabled`            TINYINT(1)        NOT NULL DEFAULT 1,
    `allowed_auth_types`    SET('session','api_key','internal','ed25519_panel','guest')
                            NOT NULL DEFAULT 'session,api_key,internal',
    `rate_limit_per_minute` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `max_records_per_hour`  INT UNSIGNED      NULL DEFAULT NULL,
    `special_access`        TINYINT UNSIGNED  NOT NULL DEFAULT 1 COMMENT '0=Disabled, 1=Available',
    `updated_at`            DATETIME(6)       NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`tier_id`, `api_method_id`),
    KEY `idx_tier_api_enabled` (`tier_id`, `is_enabled`, `special_access`),
    CONSTRAINT `fk_tier_api_tier` FOREIGN KEY (`tier_id`)
        REFERENCES `p_core_tiers` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_tier_api_method` FOREIGN KEY (`api_method_id`)
        REFERENCES `p_core_api_methods` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_api_methods` LIKE `p_core_api_methods`;
CREATE TABLE IF NOT EXISTS `c_core_api_methods` LIKE `p_core_api_methods`;
CREATE TABLE IF NOT EXISTS `s_core_api_methods` LIKE `p_core_api_methods`;

CREATE TABLE IF NOT EXISTS `h_core_tier_api_methods` LIKE `p_core_tier_api_methods`;
CREATE TABLE IF NOT EXISTS `c_core_tier_api_methods` LIKE `p_core_tier_api_methods`;
CREATE TABLE IF NOT EXISTS `s_core_tier_api_methods` LIKE `p_core_tier_api_methods`;

-- ============================================================================
-- Table Structure: p_core_sync_outbox & p_core_sync_inbox (One-Way Panel Hub)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_sync_outbox` (
    `id`              BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `event_uuid`      CHAR(36)         NULL DEFAULT NULL,
    `module_name`     VARCHAR(64)      NOT NULL DEFAULT '',
    `record_id`       BIGINT UNSIGNED  NOT NULL DEFAULT 0,
    `entity_type`     VARCHAR(48)      NULL DEFAULT NULL,
    `entity_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `operation`       VARCHAR(16)      NOT NULL DEFAULT 'upsert' COMMENT 'create, update, delete, upsert',
    `payload_json`    JSON             NULL DEFAULT NULL,
    `payload_hash`    CHAR(64)         NULL DEFAULT NULL,
    `debounce_until`  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `status`          VARCHAR(16)      NOT NULL DEFAULT 'pending'
        COMMENT 'pending, processing, claimed, completed, acked, failed',
    `attempts`        INT UNSIGNED     NOT NULL DEFAULT 0,
    `locked_at`       DATETIME         NULL DEFAULT NULL,
    `last_error`      VARCHAR(1000)    NULL DEFAULT NULL,
    `available_at`    DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `claimed_at`      DATETIME(6)      NULL DEFAULT NULL,
    `acked_at`        DATETIME(6)      NULL DEFAULT NULL,
    `special_access`  TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at`      DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at`      DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_sync_outbox_uuid` (`event_uuid`),
    UNIQUE KEY `uniq_shop_outbox_entity_op` (`entity_type`, `entity_id`, `operation`),
    KEY `idx_sync_outbox_status_avail` (`special_access`, `status`, `available_at`, `id`),
    KEY `idx_shop_outbox_due` (`status`, `debounce_until`),
    KEY `idx_shop_outbox_lock` (`status`, `locked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_sync_outbox` LIKE `p_core_sync_outbox`;
CREATE TABLE IF NOT EXISTS `c_core_sync_outbox` LIKE `p_core_sync_outbox`;
CREATE TABLE IF NOT EXISTS `s_core_sync_outbox` LIKE `p_core_sync_outbox`;

CREATE TABLE IF NOT EXISTS `p_core_sync_inbox` (
    `id`               BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `event_uuid`       CHAR(36)         NOT NULL,
    `source_tier_id`   TINYINT UNSIGNED NOT NULL,
    `module_name`      VARCHAR(64)      NOT NULL,
    `source_record_id` BIGINT UNSIGNED  NOT NULL,
    `local_record_id`  BIGINT UNSIGNED  NULL DEFAULT NULL,
    `operation`        VARCHAR(16)      NOT NULL DEFAULT 'upsert',
    `payload_hash`     CHAR(64)         NOT NULL,
    `status`           VARCHAR(16)      NOT NULL DEFAULT 'applied' COMMENT 'applied, duplicate, rejected',
    `special_access`   TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `applied_at`       DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_sync_inbox_uuid` (`event_uuid`),
    KEY `idx_sync_inbox_source_lookup` (`source_tier_id`, `module_name`, `source_record_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_sync_inbox` LIKE `p_core_sync_inbox`;
CREATE TABLE IF NOT EXISTS `c_core_sync_inbox` LIKE `p_core_sync_inbox`;
CREATE TABLE IF NOT EXISTS `s_core_sync_inbox` LIKE `p_core_sync_inbox`;

-- ============================================================================
-- Table Structure: p_core_security_config_versions (Permission & API Versioning)
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_core_security_config_versions` (
    `id`              BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `entity_type`     VARCHAR(32)      NOT NULL COMMENT 'system_api, system_profiles, system_access',
    `entity_id`       INT UNSIGNED     NOT NULL,
    `tier_id`         TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `version_no`      INT UNSIGNED     NOT NULL DEFAULT 1,
    `change_reason`   VARCHAR(191)     NOT NULL DEFAULT 'configuration_update',
    `before_snapshot` JSON             NULL DEFAULT NULL,
    `after_snapshot`  JSON             NOT NULL,
    `snapshot_hash`   CHAR(64)         NOT NULL,
    `actor_id`        INT UNSIGNED     NOT NULL DEFAULT 1,
    `request_id`      VARCHAR(64)      NULL DEFAULT NULL,
    `special_access`  TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at`      DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    KEY `idx_sec_cfg_ver_entity` (`special_access`, `tier_id`, `entity_type`, `entity_id`, `version_no` DESC)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_security_config_versions` LIKE `p_core_security_config_versions`;
CREATE TABLE IF NOT EXISTS `c_core_security_config_versions` LIKE `p_core_security_config_versions`;
CREATE TABLE IF NOT EXISTS `s_core_security_config_versions` LIKE `p_core_security_config_versions`;
