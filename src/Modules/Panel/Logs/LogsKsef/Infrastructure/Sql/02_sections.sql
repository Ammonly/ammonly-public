-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/LogsKsef - Sections (#1063 Panel Exclusively)
-- ============================================================================

DELETE FROM `t1_core_section_records` WHERE `module_id` = 71;

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(106301, 1063, 'progress', 'Synchronization Progress & Stage', 'bi bi-bar-chart-steps', 10, 1, 1, 1, 1, 1),
(106302, 1063, 'references', 'Invoice & KSeF References', 'bi bi-qr-code-scan', 20, 0, 1, 1, 1, 1),
(106303, 1063, 'telemetry', 'HTTP Telemetry & Diagnostics', 'bi bi-terminal', 30, 0, 1, 1, 1, 1),
(106304, 1063, 'system', 'Metadata', 'bi bi-gear', 40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;
