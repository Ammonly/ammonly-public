-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Domain Module: User/Suppliers - Relations (Module 96)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(26, 'suppliers_products', 'Products', 96, 90, 'supplier_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 10, 1, 1),
(27, 'suppliers_services', 'Services', 96, 91, 'supplier_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 20, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`              = VALUES(`label`),
    `target_module_ids`  = VALUES(`target_module_ids`),
    `allowed_actions`    = VALUES(`allowed_actions`);

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('suppliers_digitals', 'Digitals', 96, 99, 'supplier_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 25, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`);
