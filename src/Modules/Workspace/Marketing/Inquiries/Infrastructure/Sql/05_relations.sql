-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Inquiries - Relations (Module 102)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('contacts_inquiries', 'Inquiries', 38, 102, 'contact_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 60, 1, 1),
('companies_inquiries', 'Inquiries', 39, 102, 'company_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 60, 1, 1),
('products_inquiries', 'Inquiries', 90, 102, 'product_id', NULL, '1:M',
 '["create","refresh"]', 1, 50, 1, 1),
('services_inquiries', 'Inquiries', 91, 102, 'service_id', NULL, '1:M',
 '["create","refresh"]', 1, 50, 1, 1),
('opportunities_inquiries', 'Inquiries', 86, 102, 'opportunity_id', NULL, '1:M',
 '["create","select","refresh"]', 1, 20, 1, 1),
('inquiries_opportunities', 'Opportunities', 102, 86, 'inquiry_id', NULL, '1:M',
 '["refresh"]', 1, 10, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
