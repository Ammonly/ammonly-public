-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/KnowledgeBase - Relations (Module 101)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(32, 'kb_child_articles', 'Child Articles', 101, 101, 'parent_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`);

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('products_knowledge_base', 'Knowledge Base', 90, 101, 'product_id', NULL, '1:M',
 '["create","refresh"]', 1, 45, 1, 1),
('services_knowledge_base', 'Knowledge Base', 91, 101, 'service_id', NULL, '1:M',
 '["create","refresh"]', 1, 45, 1, 1),
('digitals_knowledge_base', 'Knowledge Base', 99, 101, 'digital_id', NULL, '1:M',
 '["create","refresh"]', 1, 45, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`);
