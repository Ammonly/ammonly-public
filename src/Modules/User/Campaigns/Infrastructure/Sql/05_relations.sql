-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Campaigns - Relations (Module 105)
-- 1:M tab to Newsletter Events (95) & M:M tab to Contacts (38)
-- ============================================================================

INSERT INTO `p_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('campaigns_inquiries', 'Inquiries', 105, 102, 'campaign_id', NULL, '1:M',
 '["create","refresh"]', 1, 15, 1, 1),
('campaigns_newsletter', 'Newsletter', 105, 95, 'campaign_id', NULL, '1:M',
 '["create","refresh"]', 1, 20, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);

INSERT INTO `p_core_relation_mm_records`
(`name`, `label`, `source_module_ids`, `target_module_ids`, `intermediate_table`,
 `relation_type`, `view_scope`, `record_limit`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('campaigns_contacts', 'Contacts', '[105]', '[38]', 'c_rel_campaigns_contacts_records',
 'M:M', 'detail', 20, '["create","select","refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_ids` = VALUES(`source_module_ids`),
    `target_module_ids` = VALUES(`target_module_ids`),
    `intermediate_table` = VALUES(`intermediate_table`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
