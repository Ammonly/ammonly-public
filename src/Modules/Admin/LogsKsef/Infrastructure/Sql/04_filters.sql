-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/LogsKsef - System Filters (#1063 Panel & #71 CRM)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(1063, 'all', 'All KSeF Operations', 'bi bi-cloud-check',
 CONCAT('["trace_id","direction","operation_stage","sync_status","progress_percent",',
   '"invoice_number","ksef_number","http_status","duration_ms","created_at"]'),
 'id', 'DESC', 25, 1, 1, 'public', NULL, 1, 1),
(1063, 'failed', 'Failed & Retrying', 'bi bi-exclamation-octagon',
 CONCAT('["trace_id","direction","operation_stage","sync_status","progress_percent",',
   '"invoice_number","http_status","error_message","created_at"]'),
 'id', 'DESC', 25, 0, 1, 'public',
 '[{"field":"sync_status","operator":"equals","value":"failed"}]', 1, 1),

(71, 'all', 'All KSeF Operations', 'bi bi-cloud-check',
 CONCAT('["trace_id","direction","operation_stage","sync_status","progress_percent",',
   '"invoice_number","ksef_number","http_status","duration_ms","created_at"]'),
 'id', 'DESC', 25, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`);
