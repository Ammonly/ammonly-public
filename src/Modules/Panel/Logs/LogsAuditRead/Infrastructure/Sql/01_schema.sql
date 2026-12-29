-- For full copyright and license information, please see the LICENSE.md file.

CREATE TABLE IF NOT EXISTS `t1_logs_audit_read_records` (
    `id`             BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `module_name`    VARCHAR(64)      NOT NULL,
    `record_id`      BIGINT UNSIGNED  NULL DEFAULT NULL,
    `filter_json`    JSON             NULL DEFAULT NULL,
    `actor_id`       INT UNSIGNED     NULL DEFAULT NULL,
    `actor_tier_id`  INT UNSIGNED     NOT NULL DEFAULT 1 COMMENT 'Registered tier ID',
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
    KEY `idx_t1_logs_audit_read_records_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `t2_logs_audit_read_records` LIKE `t1_logs_audit_read_records`;

CREATE TABLE IF NOT EXISTS `t3_logs_audit_read_records` LIKE `t1_logs_audit_read_records`;
