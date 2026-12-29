-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Forms - Relations (Module 145)
-- 1:M tabs exposing submission & GDPR consent evidence on Contacts (38),
-- Companies (39), Tickets (50), Inquiries (102), and Campaigns (105)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
('contacts_forms', 'Forms', 38, 145, 'contact_id', NULL, '1:M',
 '["create","refresh"]', 1, 82, 1, 1),
('companies_forms', 'Forms', 39, 145, 'company_id', NULL, '1:M',
 '["refresh"]', 1, 85, 1, 1),
('tickets_forms', 'Forms', 50, 145, 'ticket_id', NULL, '1:M',
 '["refresh"]', 1, 85, 1, 1),
('inquiries_forms', 'Forms', 102, 145, 'inquiry_id', NULL, '1:M',
 '["refresh"]', 1, 85, 1, 1),
('campaigns_forms', 'Forms', 105, 145, 'campaign_id', NULL, '1:M',
 '["create","refresh"]', 1, 22, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`),
    `sort_order` = VALUES(`sort_order`);
