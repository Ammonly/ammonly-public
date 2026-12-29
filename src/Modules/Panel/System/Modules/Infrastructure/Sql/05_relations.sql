-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- System Module: Admin/Modules - Relations (Module 1)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(1, 'module_fields',    'Fields',    1, 10, 'module_id', NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1),
(2, 'module_filters',   'Filters',   1, 11, 'module_id', NULL, '1:M', '["create","refresh"]', 1, 20, 1, 1),
(3, 'module_picklists', 'Picklists', 1, 19, 'module_id', NULL, '1:M', '["create","refresh"]', 1, 30, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`              = VALUES(`label`),
    `target_module_ids`  = VALUES(`target_module_ids`),
    `allowed_actions`    = VALUES(`allowed_actions`);
