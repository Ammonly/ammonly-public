-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Domain Module: User/Calendar - Relations (Module 84)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('calendar_entities', 'Sub-events', 84, 84, 'parent_id', NULL, '1:M',
 '["create","refresh"]', 1, 70, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`              = VALUES(`label`),
    `source_module_id`   = VALUES(`source_module_id`),
    `target_module_id`   = VALUES(`target_module_id`),
    `target_field_key`   = VALUES(`target_field_key`),
    `target_module_ids`  = VALUES(`target_module_ids`),
    `relation_type`      = VALUES(`relation_type`),
    `allowed_actions`    = VALUES(`allowed_actions`);
