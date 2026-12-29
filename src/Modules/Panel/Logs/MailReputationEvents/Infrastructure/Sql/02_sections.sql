-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(5901, 59, 'basic', 'Telemetry Event Details', 'bi bi-journal-medical', 10, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `icon_class` = VALUES(`icon_class`),
  `sort_order` = VALUES(`sort_order`);
