-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_logs_audit_actions_records` (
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
    `actor_tier_id`       INT UNSIGNED     NOT NULL DEFAULT 1 COMMENT 'Registered tier ID',
    `ip_address`          VARCHAR(45)      NOT NULL DEFAULT '0.0.0.0',
    `request_id`          VARCHAR(64)      NULL DEFAULT NULL,
    `prev_hash`           VARCHAR(64)      NULL DEFAULT NULL,
    `record_hash`         VARCHAR(64)      NULL DEFAULT NULL,
    `special_access`      TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_at`          DATETIME(6)      NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_t1_audit_act_hash`     (`download_hash`),
    KEY `idx_t1_audit_act_module`         (`module_name`, `action_name`),
    KEY `idx_t1_audit_act_actor`          (`actor_tier_id`, `actor_id`, `created_at` DESC),
    KEY `idx_t1_audit_act_special_access` (`special_access`),
    KEY `idx_t1_audit_act_created_at`     (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_logs_audit_actions_records` LIKE `t1_logs_audit_actions_records`;

CREATE TABLE IF NOT EXISTS `t3_logs_audit_actions_records` LIKE `t1_logs_audit_actions_records`;
