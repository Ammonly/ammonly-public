-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/SyncMonitor - Field Definitions (Module 1062)
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `special_access`, `created_by`, `owner`)
VALUES
-- Section 106201: Basic
(1062, 106201, 'trace_id', 'mon.trace_id', 'Trace ID', 1001,
 1, 1, 1, 0, 0, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'direction', 'mon.direction', 'Direction', 6001,
 1, 1, 1, 0, 0, 1, 20, 195, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'module_name', 'mon.module_name', 'Module', 1001,
 1, 1, 1, 0, 0, 1, 30, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'source_record_id', 'mon.source_record_id', 'Source ID', 2001,
 1, 1, 1, 0, 0, 1, 40, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'target_record_id', 'mon.target_record_id', 'Target ID', 2001,
 1, 1, 0, 0, 0, 1, 50, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'http_method', 'mon.http_method', 'Method', 1001,
 1, 1, 1, 0, 0, 1, 60, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'endpoint_url', 'mon.endpoint_url', 'Endpoint', 1001,
 1, 1, 1, 0, 0, 1, 70, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'http_status', 'mon.http_status', 'HTTP Code', 2001,
 1, 1, 1, 0, 0, 1, 80, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'duration_ms', 'mon.duration_ms', 'Duration (ms)', 2001,
 1, 1, 1, 0, 0, 1, 90, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106201, 'status', 'mon.status', 'Status', 6001,
 1, 1, 1, 0, 0, 1, 100, 197, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 106202: Payloads
(1062, 106202, 'diff_summary', 'mon.diff_summary', 'Diff / Changes', 1002,
 0, 0, 0, 0, 0, 1, 110, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 106203: System
(1062, 106203, 'id', 'mon.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 120, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1062, 106203, 'created_at', 'mon.created_at', 'Event Date', 4002,
 1, 1, 1, 0, 1, 1, 130, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`),
    `section_id`        = VALUES(`section_id`);
