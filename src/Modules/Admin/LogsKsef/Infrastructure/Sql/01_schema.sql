-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/LogsKsef - Synchronization Progress & Audit Log Schema
-- ============================================================================

CREATE TABLE IF NOT EXISTS `p_logs_ksef_sync_records` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `trace_id` varchar(64) NOT NULL,
  `direction` varchar(32) NOT NULL DEFAULT 'outbound_sales'
    COMMENT 'outbound_sales, inbound_purchases, auth_session, upo_retrieval, offline_resync',
  `operation_stage` varchar(48) NOT NULL DEFAULT 'pre_flight_xsd'
    COMMENT 'pre_flight_xsd, auth_challenge, token_redeem, session_open, invoice_encrypt_upload, completed, failed',
  `sync_status` varchar(32) NOT NULL DEFAULT 'queued'
    COMMENT 'queued, in_progress, retrying, completed, partial_error, failed, blocked_safety_guard',
  `total_items` int(10) unsigned NOT NULL DEFAULT 1,
  `processed_items` int(10) unsigned NOT NULL DEFAULT 0,
  `accepted_items` int(10) unsigned NOT NULL DEFAULT 0,
  `rejected_items` int(10) unsigned NOT NULL DEFAULT 0,
  `progress_percent` tinyint(3) unsigned NOT NULL DEFAULT 0 COMMENT '0..100 completion percentage',
  `attempt_number` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `max_attempts` tinyint(3) unsigned NOT NULL DEFAULT 5,
  `next_retry_at` datetime(6) DEFAULT NULL,
  `structure_id` int(10) unsigned DEFAULT NULL,
  `seller_nip` varchar(32) DEFAULT NULL,
  `invoice_module` varchar(32) DEFAULT 'invoices',
  `invoice_id` int(10) unsigned DEFAULT NULL,
  `invoice_number` varchar(64) DEFAULT NULL,
  `environment_mode` varchar(32) NOT NULL DEFAULT 'disabled' COMMENT 'disabled, mock, test, demo',
  `ksef_session_ref` varchar(64) DEFAULT NULL,
  `ksef_invoice_ref` varchar(64) DEFAULT NULL,
  `ksef_number` varchar(40) DEFAULT NULL,
  `upo_reference_number` varchar(64) DEFAULT NULL,
  `http_method` varchar(10) DEFAULT NULL,
  `endpoint_path` varchar(255) DEFAULT NULL,
  `http_status` smallint(5) unsigned DEFAULT NULL,
  `duration_ms` int(10) unsigned NOT NULL DEFAULT 0,
  `ksef_exception_code` varchar(64) DEFAULT NULL,
  `error_message` text DEFAULT NULL,
  `sanitized_metadata_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL
    CHECK (json_valid(`sanitized_metadata_json`)),
  `special_access` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  `created_by` int(10) unsigned NOT NULL DEFAULT 1,
  `owner` int(10) unsigned NOT NULL DEFAULT 1,
  `co_owners` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`co_owners`)),
  PRIMARY KEY (`id`),
  KEY `idx_ksef_log_trace` (`trace_id`),
  KEY `idx_ksef_log_status_created` (`sync_status`, `created_at` DESC),
  KEY `idx_ksef_log_invoice` (`invoice_module`, `invoice_id`, `created_at` DESC),
  KEY `idx_ksef_log_session` (`ksef_session_ref`),
  KEY `idx_ksef_log_retry` (`sync_status`, `next_retry_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `c_logs_ksef_sync_records` LIKE `p_logs_ksef_sync_records`;
CREATE TABLE IF NOT EXISTS `h_logs_ksef_sync_records` LIKE `p_logs_ksef_sync_records`;
CREATE TABLE IF NOT EXISTS `s_logs_ksef_sync_records` LIKE `p_logs_ksef_sync_records`;
