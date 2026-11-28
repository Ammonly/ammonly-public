-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: LogsAiChat (#143) - Per-Tier AI Threads, Proposals & Audit Logs
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_mod_ai_threads_records` (
    `id`                 BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `thread_uuid`        CHAR(36) NOT NULL,
    `human_user_id`      INT(10) UNSIGNED NOT NULL,
    `ai_user_id`         INT(10) UNSIGNED NOT NULL,
    `integration_id`     INT(10) UNSIGNED NOT NULL,
    `title`              VARCHAR(190) NOT NULL DEFAULT 'New Conversation',
    `context_module`     VARCHAR(64) DEFAULT NULL,
    `context_record_id`  INT(10) UNSIGNED DEFAULT NULL,
    `turns_json`         LONGTEXT DEFAULT NULL,
    `message_count`      INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `total_tokens`       INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `last_message_at`    DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `special_access`     TINYINT(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '0=Hidden, 1=Available, 2=Archived, 3=Deleted',
    `created_by`         INT(10) UNSIGNED NOT NULL DEFAULT 1,
    `owner`              INT(10) UNSIGNED NOT NULL DEFAULT 1,
    `co_owners`          JSON DEFAULT NULL,
    `shared_with`        JSON DEFAULT NULL,
    `is_shared`          TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `created_at`         DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `updated_at`         DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ai_threads_uuid` (`thread_uuid`),
    KEY `idx_ai_threads_human_recent` (`human_user_id`, `special_access`, `last_message_at` DESC),
    KEY `idx_ai_threads_ai_user` (`ai_user_id`),
    KEY `idx_ai_threads_owner` (`owner`),
    KEY `idx_ai_threads_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_ai_threads_records` LIKE `p_mod_ai_threads_records`;
CREATE TABLE IF NOT EXISTS `c_mod_ai_threads_records` LIKE `p_mod_ai_threads_records`;
CREATE TABLE IF NOT EXISTS `s_mod_ai_threads_records` LIKE `p_mod_ai_threads_records`;

CREATE TABLE IF NOT EXISTS `p_mod_ai_proposals_records` (
    `id`                    BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `proposal_token`        CHAR(48) NOT NULL,
    `thread_id`             BIGINT(20) UNSIGNED NOT NULL,
    `human_user_id`         INT(10) UNSIGNED NOT NULL,
    `ai_user_id`            INT(10) UNSIGNED NOT NULL,
    `integration_id`        INT(10) UNSIGNED NOT NULL,
    `target_tier`           VARCHAR(24) NOT NULL,
    `target_module`         VARCHAR(64) NOT NULL,
    `http_method`           VARCHAR(10) NOT NULL,
    `endpoint_path`         VARCHAR(255) NOT NULL,
    `target_record_id`      INT(10) UNSIGNED DEFAULT NULL,
    `confirmation_mode`     VARCHAR(24) NOT NULL DEFAULT 'single_confirm',
    `confirmation_step`     TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
    `status`                VARCHAR(24) NOT NULL DEFAULT 'pending',
    `snapshot_hash`         CHAR(64) DEFAULT NULL,
    `summary_text`          TEXT NOT NULL,
    `payload_json`          LONGTEXT NOT NULL,
    `warnings_json`         LONGTEXT DEFAULT NULL,
    `follow_ups_json`       LONGTEXT DEFAULT NULL,
    `selected_options_json` LONGTEXT DEFAULT NULL,
    `result_json`           LONGTEXT DEFAULT NULL,
    `expires_at`            DATETIME(3) NOT NULL,
    `confirmed_at`          DATETIME(3) DEFAULT NULL,
    `special_access`        TINYINT(3) UNSIGNED NOT NULL DEFAULT 1,
    `created_by`            INT(10) UNSIGNED NOT NULL DEFAULT 1,
    `owner`                 INT(10) UNSIGNED NOT NULL DEFAULT 1,
    `co_owners`             JSON DEFAULT NULL,
    `shared_with`           JSON DEFAULT NULL,
    `is_shared`             TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `created_at`            DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    `updated_at`            DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ai_proposals_token` (`proposal_token`),
    KEY `idx_ai_proposals_human_status` (`human_user_id`, `status`, `expires_at`),
    KEY `idx_ai_proposals_thread` (`thread_id`),
    KEY `idx_ai_proposals_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_mod_ai_proposals_records` LIKE `p_mod_ai_proposals_records`;
CREATE TABLE IF NOT EXISTS `c_mod_ai_proposals_records` LIKE `p_mod_ai_proposals_records`;
CREATE TABLE IF NOT EXISTS `s_mod_ai_proposals_records` LIKE `p_mod_ai_proposals_records`;

CREATE TABLE IF NOT EXISTS `p_logs_ai_chat_records` (
    `id`                 BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_id`         VARCHAR(64) NOT NULL,
    `thread_id`          BIGINT(20) UNSIGNED DEFAULT NULL,
    `proposal_id`        BIGINT(20) UNSIGNED DEFAULT NULL,
    `tier_id`            TINYINT(3) UNSIGNED NOT NULL DEFAULT 1,
    `tier_code`          VARCHAR(24) NOT NULL DEFAULT 'panel',
    `human_user_id`      INT(10) UNSIGNED NOT NULL,
    `ai_user_id`         INT(10) UNSIGNED NOT NULL,
    `integration_id`     INT(10) UNSIGNED NOT NULL,
    `model_identifier`   VARCHAR(120) NOT NULL DEFAULT '',
    `schema_hash`        CHAR(64) NOT NULL DEFAULT '',
    `context_module`     VARCHAR(64) DEFAULT NULL,
    `context_record_id`  INT(10) UNSIGNED DEFAULT NULL,
    `target_module`      VARCHAR(64) DEFAULT NULL,
    `http_method`        VARCHAR(10) NOT NULL DEFAULT 'GET',
    `policy_outcome`     VARCHAR(32) NOT NULL DEFAULT 'executed_get',
    `prompt_preview`     VARCHAR(255) NOT NULL DEFAULT '',
    `response_preview`   VARCHAR(255) NOT NULL DEFAULT '',
    `prompt_tokens`      INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `completion_tokens`  INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `total_tokens`       INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `duration_ms`        INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `ip_address`         VARCHAR(45) NOT NULL DEFAULT '',
    `special_access`     TINYINT(3) UNSIGNED NOT NULL DEFAULT 1,
    `created_by`         INT(10) UNSIGNED NOT NULL DEFAULT 1,
    `owner`              INT(10) UNSIGNED DEFAULT NULL,
    `co_owners`          JSON DEFAULT NULL,
    `shared_with`        JSON DEFAULT NULL,
    `is_shared`          TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `created_at`         DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (`id`),
    KEY `idx_logs_ai_req_id` (`request_id`),
    KEY `idx_logs_ai_created` (`special_access`, `created_at` DESC),
    KEY `idx_logs_ai_human_created` (`human_user_id`, `created_at` DESC),
    KEY `idx_logs_ai_bot_created` (`ai_user_id`, `created_at` DESC),
    KEY `idx_logs_ai_integ_created` (`integration_id`, `created_at` DESC),
    KEY `idx_logs_ai_outcome_created` (`policy_outcome`, `created_at` DESC),
    KEY `idx_logs_ai_shared` (`is_shared`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_logs_ai_chat_records` LIKE `p_logs_ai_chat_records`;
CREATE TABLE IF NOT EXISTS `c_logs_ai_chat_records` LIKE `p_logs_ai_chat_records`;
CREATE TABLE IF NOT EXISTS `s_logs_ai_chat_records` LIKE `p_logs_ai_chat_records`;

CREATE TABLE IF NOT EXISTS `p_logs_ai_chat_payloads_records` (
    `log_id`               BIGINT(20) UNSIGNED NOT NULL,
    `request_id`           VARCHAR(64) NOT NULL,
    `prompt_redacted`      MEDIUMTEXT NOT NULL,
    `response_markdown`    MEDIUMTEXT NOT NULL,
    `ui_cards_json`        MEDIUMTEXT DEFAULT NULL,
    `subrequests_json`     MEDIUMTEXT DEFAULT NULL,
    `error_detail`         TEXT DEFAULT NULL,
    `created_at`           DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (`log_id`),
    KEY `idx_logs_ai_pay_req` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `h_logs_ai_chat_payloads_records` LIKE `p_logs_ai_chat_payloads_records`;
CREATE TABLE IF NOT EXISTS `c_logs_ai_chat_payloads_records` LIKE `p_logs_ai_chat_payloads_records`;
CREATE TABLE IF NOT EXISTS `s_logs_ai_chat_payloads_records` LIKE `p_logs_ai_chat_payloads_records`;
