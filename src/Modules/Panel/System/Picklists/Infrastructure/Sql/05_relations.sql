-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- System Module: Admin/Picklists - Relations (Module 19)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(4, 'picklist_values', 'Values', 19, 10, 'picklist_id', NULL, '1:M', '["create","refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`              = VALUES(`label`),
    `target_module_ids`  = VALUES(`target_module_ids`),
    `allowed_actions`    = VALUES(`allowed_actions`);
