-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Opportunities - Relations (Module 86)
-- ============================================================================

-- 1:M Relations
INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('opportunities_sub_opportunities', 'Sub-opportunities', 86, 86, 'parent_id',
 NULL, '1:M', '["create","refresh"]', 1, 30, 1, 1),
('companies_opportunities', 'Sales Opportunities', 39, 86, 'company_id',
 NULL, '1:M', '["create","select","refresh"]', 1, 15, 1, 1),
('partners_opportunities', 'Sales Opportunities', 40, 86, 'partner_id',
 NULL, '1:M', '["create","select","refresh"]', 1, 15, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `allowed_actions` = VALUES(`allowed_actions`);

-- M:M Relations
INSERT INTO `t1_core_relation_mm_records`
(`name`, `label`, `source_module_ids`, `target_module_ids`, `intermediate_table`,
 `relation_type`, `view_scope`, `record_limit`, `allowed_actions`, `is_active`,
 `sort_order`, `created_by`, `owner`)
VALUES
('opportunities_contacts', 'Contacts', '[86]', '[38]',
 't2_rel_opportunities_contacts_records', 'M:M', 'detail', 20,
 '["create","select","refresh"]', 1, 10, 1, 1),
('opportunities_products', 'Products', '[86]', '[90]',
 't2_rel_opportunities_products_records', 'M:M', 'detail', 20,
 '["create","select","refresh"]', 1, 30, 1, 1),
('opportunities_services', 'Services', '[86]', '[91]',
 't2_rel_opportunities_services_records', 'M:M', 'detail', 20,
 '["create","select","refresh"]', 1, 40, 1, 1),
('opportunities_documents', 'Documents', '[86]', '[79]',
 't2_rel_opportunities_documents_records', 'M:M', 'detail', 20,
 '["create","select","refresh"]', 1, 50, 1, 1),
('opportunities_emails', 'Emails', '[86]', '[67]',
 't2_rel_opportunities_emails_records', 'M:M', 'detail', 20,
 '["create","select","refresh"]', 1, 60, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_ids` = VALUES(`source_module_ids`),
    `target_module_ids` = VALUES(`target_module_ids`),
    `intermediate_table` = VALUES(`intermediate_table`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
