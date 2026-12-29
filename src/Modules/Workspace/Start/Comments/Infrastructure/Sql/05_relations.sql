-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Comments - Relations (Module 85)
-- ============================================================================

INSERT INTO `t1_core_relation_1m_records`
(`id`, `name`, `label`, `source_module_id`, `target_module_id`, `target_field_key`,
 `target_module_ids`, `relation_type`, `allowed_actions`, `is_active`, `sort_order`,
 `created_by`, `owner`)
VALUES
(301, 'companies_comments', 'Comments', 39, 85, 'company_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(302, 'partners_comments', 'Comments', 40, 85, 'partner_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(303, 'contacts_comments', 'Comments', 38, 85, 'contact_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(304, 'projects_comments', 'Comments', 75, 85, 'project_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(305, 'contracts_comments', 'Comments', 51, 85, 'contract_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(306, 'tickets_comments', 'Comments', 50, 85, 'ticket_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(307, 'project_stages_comments', 'Comments', 76, 85, 'stage_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(308, 'project_tasks_comments', 'Comments', 77, 85, 'task_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(309, 'products_comments', 'Comments', 90, 85, 'target_record_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(310, 'services_comments', 'Comments', 91, 85, 'target_record_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(311, 'documents_comments', 'Comments', 79, 85, 'target_record_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1),
(312, 'opportunities_comments', 'Comments', 86, 85, 'opportunity_id',
 NULL, '1:M', '["create","refresh"]', 1, 15, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `source_module_id` = VALUES(`source_module_id`),
    `target_module_id` = VALUES(`target_module_id`),
    `target_field_key` = VALUES(`target_field_key`),
    `allowed_actions` = VALUES(`allowed_actions`);
