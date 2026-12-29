-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_logs_audit_update_records` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_name`    VARCHAR(64)      NOT NULL,
    `record_id`      BIGINT UNSIGNED  NOT NULL,
    `field_key`      VARCHAR(64)      NOT NULL,
    `old_value`      TEXT             NULL DEFAULT NULL,
    `new_value`      TEXT             NULL DEFAULT NULL,
    `actor_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `actor_tier_id`  INT UNSIGNED     NOT NULL DEFAULT 1 COMMENT 'Registered tier ID',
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
    KEY `idx_t1_logs_audit_update_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_logs_audit_update_records` LIKE `t1_logs_audit_update_records`;

CREATE TABLE IF NOT EXISTS `t3_logs_audit_update_records` LIKE `t1_logs_audit_update_records`;
