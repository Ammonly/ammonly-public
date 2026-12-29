-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_logs_audit_create_records` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_name`    VARCHAR(64)      NOT NULL,
    `record_id`      BIGINT UNSIGNED  NOT NULL,
    `payload`        JSON             NOT NULL,
    `actor_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `actor_tier_id`  INT UNSIGNED     NOT NULL DEFAULT 1 COMMENT 'Registered tier ID',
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

CREATE TABLE IF NOT EXISTS `t2_logs_audit_create_records` LIKE `t1_logs_audit_create_records`;

CREATE TABLE IF NOT EXISTS `t3_logs_audit_create_records` LIKE `t1_logs_audit_create_records`;

CREATE TABLE IF NOT EXISTS `t1_core_audit_chain_checkpoints` (
    `table_name`       VARCHAR(64)     NOT NULL,
    `last_pruned_id`   BIGINT UNSIGNED NOT NULL,
    `last_pruned_hash` VARCHAR(64)     NOT NULL,
    `checkpoint_hmac`  VARCHAR(64)     NOT NULL,
    `updated_at`       DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`table_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_core_audit_chain_checkpoints` LIKE `t1_core_audit_chain_checkpoints`;

CREATE TABLE IF NOT EXISTS `t3_core_audit_chain_checkpoints` LIKE `t1_core_audit_chain_checkpoints`;
