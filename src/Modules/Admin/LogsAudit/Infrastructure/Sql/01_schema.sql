-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- System Core Schema: Centralized CRUD Audit Logging Tables
-- ============================================================================

-- Table Structure: p_logs_audit_create_records
CREATE TABLE IF NOT EXISTS `p_logs_audit_create_records` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_name`    VARCHAR(64)      NOT NULL,
    `record_id`      BIGINT UNSIGNED  NOT NULL,
    `payload`        JSON             NOT NULL,
    `actor_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `actor_tier_id`  TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=platform, 2=helpdesk, 3=user',
    `ip_address`     VARCHAR(45)      NOT NULL,
    `request_id`     VARCHAR(64)      NULL DEFAULT NULL,
    `prev_hash`      VARCHAR(64)      NULL DEFAULT NULL,
    `record_hash`    VARCHAR(64)      NULL DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    KEY `idx_audit_c_module`         (`module_name`),
    KEY `idx_audit_c_record_created` (`module_name`, `record_id`, `created_at` DESC),
    KEY `idx_audit_c_actor_tier`     (`actor_tier_id`, `actor_id`, `created_at` DESC),
    KEY `idx_audit_c_special_access` (`special_access`),
    KEY `idx_audit_c_request_id`     (`request_id`),
    KEY `idx_audit_c_created_at`     (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: p_logs_audit_read_records
CREATE TABLE IF NOT EXISTS `p_logs_audit_read_records` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_name`    VARCHAR(64)      NOT NULL,
    `record_id`      BIGINT UNSIGNED  NULL DEFAULT NULL,
    `filter_json`    JSON             NULL DEFAULT NULL,
    `actor_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `actor_tier_id`  TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=platform, 2=helpdesk, 3=user',
    `ip_address`     VARCHAR(45)      NOT NULL,
    `request_id`     VARCHAR(64)      NULL DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `owner` INT(11) UNSIGNED DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_audit_r_module`         (`module_name`),
    KEY `idx_audit_r_record_created` (`module_name`, `record_id`, `created_at` DESC),
    KEY `idx_audit_r_actor_tier`     (`actor_tier_id`, `actor_id`, `created_at` DESC),
    KEY `idx_audit_r_request_id`     (`request_id`),
    KEY `idx_audit_r_created_at`     (`created_at`),
    KEY `idx_p_logs_audit_read_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: p_logs_audit_update_records
CREATE TABLE IF NOT EXISTS `p_logs_audit_update_records` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_name`    VARCHAR(64)      NOT NULL,
    `record_id`      BIGINT UNSIGNED  NOT NULL,
    `field_key`      VARCHAR(64)      NOT NULL,
    `old_value`      TEXT             NULL DEFAULT NULL,
    `new_value`      TEXT             NULL DEFAULT NULL,
    `actor_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `actor_tier_id`  TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=platform, 2=helpdesk, 3=user',
    `ip_address`     VARCHAR(45)      NOT NULL,
    `request_id`     VARCHAR(64)      NULL DEFAULT NULL,
    `prev_hash`      VARCHAR(64)      NULL DEFAULT NULL,
    `record_hash`    VARCHAR(64)      NULL DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `owner` INT(11) UNSIGNED DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_audit_u_module`         (`module_name`),
    KEY `idx_audit_u_record_created` (`module_name`, `record_id`, `created_at` DESC),
    KEY `idx_audit_u_field`          (`field_key`),
    KEY `idx_audit_u_actor_tier`     (`actor_tier_id`, `actor_id`, `created_at` DESC),
    KEY `idx_audit_u_request_id`     (`request_id`),
    KEY `idx_audit_u_created_at`     (`created_at`),
    KEY `idx_p_logs_audit_update_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Table Structure: p_logs_audit_delete_records
CREATE TABLE IF NOT EXISTS `p_logs_audit_delete_records` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_name`    VARCHAR(64)      NOT NULL,
    `record_id`      BIGINT UNSIGNED  NOT NULL,
    `snapshot`       JSON             NOT NULL,
    `actor_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `actor_tier_id`  TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=platform, 2=helpdesk, 3=user',
    `ip_address`     VARCHAR(45)      NOT NULL,
    `request_id`     VARCHAR(64)      NULL DEFAULT NULL,
    `prev_hash`      VARCHAR(64)      NULL DEFAULT NULL,
    `record_hash`    VARCHAR(64)      NULL DEFAULT NULL,
    `special_access` TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`     DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `owner` INT(11) UNSIGNED DEFAULT NULL,
    `shared_with` JSON DEFAULT NULL,
    `is_shared` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_audit_d_module`         (`module_name`),
    KEY `idx_audit_d_record_created` (`module_name`, `record_id`, `created_at` DESC),
    KEY `idx_audit_d_actor_tier`     (`actor_tier_id`, `actor_id`, `created_at` DESC),
    KEY `idx_audit_d_request_id`     (`request_id`),
    KEY `idx_audit_d_created_at`     (`created_at`),
    KEY `idx_p_logs_audit_delete_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-Tier Physical Tables for Audit Logging
CREATE TABLE IF NOT EXISTS `h_logs_audit_create_records` LIKE `p_logs_audit_create_records`;
CREATE TABLE IF NOT EXISTS `c_logs_audit_create_records` LIKE `p_logs_audit_create_records`;
CREATE TABLE IF NOT EXISTS `s_logs_audit_create_records` LIKE `p_logs_audit_create_records`;

CREATE TABLE IF NOT EXISTS `h_logs_audit_read_records` LIKE `p_logs_audit_read_records`;
CREATE TABLE IF NOT EXISTS `c_logs_audit_read_records` LIKE `p_logs_audit_read_records`;
CREATE TABLE IF NOT EXISTS `s_logs_audit_read_records` LIKE `p_logs_audit_read_records`;

CREATE TABLE IF NOT EXISTS `h_logs_audit_update_records` LIKE `p_logs_audit_update_records`;
CREATE TABLE IF NOT EXISTS `c_logs_audit_update_records` LIKE `p_logs_audit_update_records`;
CREATE TABLE IF NOT EXISTS `s_logs_audit_update_records` LIKE `p_logs_audit_update_records`;

CREATE TABLE IF NOT EXISTS `h_logs_audit_delete_records` LIKE `p_logs_audit_delete_records`;
CREATE TABLE IF NOT EXISTS `c_logs_audit_delete_records` LIKE `p_logs_audit_delete_records`;
CREATE TABLE IF NOT EXISTS `s_logs_audit_delete_records` LIKE `p_logs_audit_delete_records`;

-- Table Structure: p_logs_audit_actions_records
CREATE TABLE IF NOT EXISTS `p_logs_audit_actions_records` (
    `id`                  BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `api_plane`           VARCHAR(16)      NOT NULL DEFAULT 'user' COMMENT 'system, user, guest',
    `module_name`         VARCHAR(64)      NOT NULL,
    `action_name`         VARCHAR(64)      NOT NULL,
    `record_ids_json`     JSON             NULL DEFAULT NULL,
    `payload_json`        JSON             NULL DEFAULT NULL,
    `file_type`           VARCHAR(16)      NULL DEFAULT NULL COMMENT 'pdf, zip, csv, xlsx, image',
    `filename`            VARCHAR(255)     NULL DEFAULT NULL,
    `physical_path`       VARCHAR(512)     NULL DEFAULT NULL,
    `download_hash`       VARCHAR(64)      NULL DEFAULT NULL,
    `is_downloaded`       TINYINT(1)       NOT NULL DEFAULT 0,
    `download_count`      INT UNSIGNED     NOT NULL DEFAULT 0,
    `downloaded_by_users` JSON             NULL DEFAULT NULL,
    `last_downloaded_at`  DATETIME(6)      NULL DEFAULT NULL,
    `actor_id`            INT UNSIGNED     NULL DEFAULT NULL,
    `actor_tier_id`       TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1=panel, 2=helpdesk, 3=crm, 4=shop',
    `ip_address`          VARCHAR(45)      NOT NULL DEFAULT '0.0.0.0',
    `request_id`          VARCHAR(64)      NULL DEFAULT NULL,
    `prev_hash`           VARCHAR(64)      NULL DEFAULT NULL,
    `record_hash`         VARCHAR(64)      NULL DEFAULT NULL,
    `special_access`      TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`          DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_p_audit_act_hash`     (`download_hash`),
    KEY `idx_p_audit_act_module`         (`module_name`, `action_name`),
    KEY `idx_p_audit_act_actor`          (`actor_tier_id`, `actor_id`, `created_at` DESC),
    KEY `idx_p_audit_act_special_access` (`special_access`),
    KEY `idx_p_audit_act_created_at`     (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_logs_audit_actions_records` LIKE `p_logs_audit_actions_records`;
CREATE TABLE IF NOT EXISTS `c_logs_audit_actions_records` LIKE `p_logs_audit_actions_records`;
CREATE TABLE IF NOT EXISTS `s_logs_audit_actions_records` LIKE `p_logs_audit_actions_records`;

-- Table Structure: p_core_audit_chain_checkpoints
CREATE TABLE IF NOT EXISTS `p_core_audit_chain_checkpoints` (
    `table_name`       VARCHAR(64)     NOT NULL,
    `last_pruned_id`   BIGINT UNSIGNED NOT NULL,
    `last_pruned_hash` VARCHAR(64)     NOT NULL,
    `checkpoint_hmac`  VARCHAR(64)     NOT NULL,
    `updated_at`       DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`table_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_core_audit_chain_checkpoints` LIKE `p_core_audit_chain_checkpoints`;
CREATE TABLE IF NOT EXISTS `c_core_audit_chain_checkpoints` LIKE `p_core_audit_chain_checkpoints`;
CREATE TABLE IF NOT EXISTS `s_core_audit_chain_checkpoints` LIKE `p_core_audit_chain_checkpoints`;
