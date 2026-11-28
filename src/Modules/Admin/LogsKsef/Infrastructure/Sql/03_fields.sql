-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/LogsKsef - Picklists (379, 380) & Fields (#1063, #71)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(379, 1063, 'ksef_log_direction', 'KSeF Sync Direction',
 'KSeF 2.0 synchronization flow direction', 1, 1, 1, 1),
(380, 1063, 'ksef_log_status', 'KSeF Log Status',
 'Execution state of KSeF synchronization session or invoice step', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 379: ksef_log_direction
(37901, 379, 'outbound_sales', 'OUT', 'Outbound Sales (Subject1)', 10, 'primary', 'bi bi-cloud-arrow-up', 1, 1, 1, 1),
(37902, 379, 'inbound_purchases', 'INB', 'Inbound Purchases (Subject2)',
 20, 'teal', 'bi bi-cloud-arrow-down', 0, 1, 1, 1),
(37903, 379, 'auth_session', 'AUT', 'Authentication & Token Session', 30, 'purple', 'bi bi-shield-lock', 0, 1, 1, 1),
(37904, 379, 'upo_retrieval', 'UPO', 'UPO Official Receipt Retrieval',
 40, 'info', 'bi bi-file-earmark-check', 0, 1, 1, 1),
(37905, 379, 'offline_resync', 'OFL', 'Offline24 Deferred Resync', 50, 'warning', 'bi bi-arrow-repeat', 0, 1, 1, 1),

-- Picklist 380: ksef_log_status
(38001, 380, 'queued', 'QUE', 'Queued', 10, 'secondary', 'bi bi-hourglass', 1, 1, 1, 1),
(38002, 380, 'in_progress', 'RUN', 'In Progress', 20, 'primary', 'bi bi-arrow-repeat', 0, 1, 1, 1),
(38003, 380, 'retrying', 'RTR', 'Retrying', 30, 'warning', 'bi bi-clock-history', 0, 1, 1, 1),
(38004, 380, 'completed', 'OK', 'Completed (100%)', 40, 'success', 'bi bi-check-circle-fill', 0, 1, 1, 1),
(38005, 380, 'partial_error', 'PRT', 'Completed with Rejections', 50, 'orange', 'bi bi-exclamation-circle', 0, 1, 1, 1),
(38006, 380, 'failed', 'ERR', 'Failed', 60, 'danger', 'bi bi-x-octagon-fill', 0, 1, 1, 1),
(38007, 380, 'blocked_safety_guard', 'BLK', 'Blocked by Safety Guard',
 70, 'dark', 'bi bi-shield-slash-fill', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`);

INSERT INTO `p_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
-- Module 1063: Panel KSeF Sync Logs
(1063, 106301, 'trace_id', 'klog.trace_id', 'Trace ID', 1001,
 1, 1, 1, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106301, 'direction', 'klog.direction', 'Direction', 6001,
 1, 1, 1, 0, 0, 1, 20, 379, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'outbound_sales', NULL, 1, 1, 1),
(1063, 106301, 'operation_stage', 'klog.operation_stage', 'Operation Stage', 1001,
 1, 1, 1, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106301, 'sync_status', 'klog.sync_status', 'Status', 6001,
 1, 1, 1, 0, 0, 1, 40, 380, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'queued', NULL, 1, 1, 1),
(1063, 106301, 'progress_percent', 'klog.progress_percent', 'Progress (%)', 2001,
 1, 1, 1, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(1063, 106301, 'total_items', 'klog.total_items', 'Total Items', 2001,
 1, 0, 1, 0, 0, 1, 55, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL, 1, 1, 1),
(1063, 106301, 'processed_items', 'klog.processed_items', 'Processed Items', 2001,
 1, 0, 1, 0, 0, 1, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(1063, 106301, 'accepted_items', 'klog.accepted_items', 'Accepted Items', 2001,
 1, 0, 1, 0, 0, 1, 65, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(1063, 106301, 'rejected_items', 'klog.rejected_items', 'Rejected Items', 2001,
 1, 0, 1, 0, 0, 1, 70, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),

(1063, 106302, 'environment_mode', 'klog.environment_mode', 'Environment', 1001,
 1, 1, 1, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'disabled', NULL, 1, 1, 1),
(1063, 106302, 'seller_nip', 'klog.seller_nip', 'Tax ID (NIP)', 1001,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106302, 'invoice_id', 'klog.invoice_id', 'Invoice ID', 2001,
 1, 1, 0, 0, 0, 1, 25, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106302, 'invoice_number', 'klog.invoice_number', 'Invoice Number', 1001,
 1, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106302, 'ksef_session_ref', 'klog.ksef_session_ref', 'Session Reference', 1001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106302, 'ksef_number', 'klog.ksef_number', 'KSeF Number', 1001,
 1, 1, 0, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106302, 'upo_reference_number', 'klog.upo_reference_number', 'UPO Reference', 1001,
 1, 1, 0, 0, 0, 1, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(1063, 106303, 'http_method', 'klog.http_method', 'HTTP Method', 1001,
 1, 1, 0, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106303, 'endpoint_path', 'klog.endpoint_path', 'Endpoint Path', 1001,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106303, 'http_status', 'klog.http_status', 'HTTP Code', 2001,
 1, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106303, 'duration_ms', 'klog.duration_ms', 'Duration (ms)', 2001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(1063, 106303, 'error_message', 'klog.error_message', 'Diagnostic Message', 1002,
 0, 1, 0, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106303, 'sanitized_metadata_json', 'klog.sanitized_metadata_json', 'Sanitized Telemetry (JSON)', 8002,
 0, 0, 0, 0, 0, 1, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

(1063, 106304, 'id', 'klog.id', 'ID', 2003,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1063, 106304, 'created_at', 'klog.created_at', 'Event Timestamp', 4002,
 1, 1, 1, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Module 71: CRM KSeF Sync Logs (Mirrored Operational Progress View)
(71, 7101, 'trace_id', 'klog.trace_id', 'Trace ID', 1001,
 1, 1, 1, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7101, 'direction', 'klog.direction', 'Direction', 6001,
 1, 1, 1, 0, 0, 1, 20, 379, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'outbound_sales', NULL, 1, 1, 1),
(71, 7101, 'operation_stage', 'klog.operation_stage', 'Operation Stage', 1001,
 1, 1, 1, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7101, 'sync_status', 'klog.sync_status', 'Status', 6001,
 1, 1, 1, 0, 0, 1, 40, 380, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'queued', NULL, 1, 1, 1),
(71, 7101, 'progress_percent', 'klog.progress_percent', 'Progress (%)', 2001,
 1, 1, 1, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(71, 7102, 'invoice_id', 'klog.invoice_id', 'Invoice', 7001,
 1, 1, 0, 0, 0, 1, 10, NULL, 'invoices', 'c_mod_invoices_records', 'id', 'invoice_number',
 NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7102, 'invoice_number', 'klog.invoice_number', 'Invoice Number', 1001,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7102, 'ksef_session_ref', 'klog.ksef_session_ref', 'Session Reference', 1001,
 1, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7102, 'ksef_number', 'klog.ksef_number', 'KSeF Number', 1001,
 1, 1, 0, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7103, 'http_status', 'klog.http_status', 'HTTP Code', 2001,
 1, 1, 0, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7103, 'duration_ms', 'klog.duration_ms', 'Duration (ms)', 2001,
 1, 1, 0, 0, 0, 1, 20, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL, 1, 1, 1),
(71, 7103, 'error_message', 'klog.error_message', 'Diagnostic Message', 1002,
 0, 1, 0, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7104, 'id', 'klog.id', 'ID', 2003,
 1, 1, 0, 0, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(71, 7104, 'created_at', 'klog.created_at', 'Event Timestamp', 4002,
 1, 1, 1, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`);
