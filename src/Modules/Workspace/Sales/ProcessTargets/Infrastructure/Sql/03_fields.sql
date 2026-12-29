-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/ProcessTargets - Fields (Modules 109 & 2109)
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `default_value`, `special_access`, `created_by`, `owner`)
VALUES
-- Module 109 (CRM)
(109, 10901, 'target_code', 'ptg.target_code', 'Target Code', 1001,
 1, 1, 0, 0, 1, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10901, 'name', 'ptg.name', 'Target Name', 1001,
 1, 1, 1, 0, 0, 0, 20, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10901, 'target_module', 'ptg.target_module', 'Target Module', 1001,
 1, 1, 1, 0, 0, 0, 30, NULL, NULL, NULL, NULL, NULL, 'opportunities', 1, 1, 1),
(109, 10901, 'metric_type', 'ptg.metric_type', 'Metric Type', 6001,
 1, 1, 1, 0, 0, 0, 40, 290, NULL, NULL, NULL, NULL, 'sum_field', 1, 1, 1),
(109, 10901, 'metric_field', 'ptg.metric_field', 'Metric Field', 1001,
 1, 1, 0, 0, 0, 0, 50, NULL, NULL, NULL, NULL, NULL, 'value', 1, 1, 1),
(109, 10901, 'qualification_stage_category', 'ptg.qualification_stage_category', 'Qualified Stage Category', 1001,
 1, 1, 1, 0, 0, 0, 60, NULL, NULL, NULL, NULL, NULL, 'won', 1, 1, 1),
(109, 10902, 'period_type', 'ptg.period_type', 'Period Type', 6001,
 1, 1, 1, 0, 0, 0, 70, 291, NULL, NULL, NULL, NULL, 'monthly', 1, 1, 1),
(109, 10902, 'period_start', 'ptg.period_start', 'Period Start', 4001,
 1, 1, 1, 0, 0, 0, 80, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10902, 'period_end', 'ptg.period_end', 'Period End', 4001,
 1, 1, 1, 0, 0, 0, 90, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10902, 'target_value', 'ptg.target_value', 'Target Value', 2002,
 1, 1, 1, 0, 0, 0, 100, NULL, NULL, NULL, NULL, NULL, '0.00', 1, 1, 1),
(109, 10902, 'currency', 'ptg.currency', 'Currency', 1001,
 1, 1, 0, 0, 0, 0, 110, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10902, 'assignee_user_id', 'ptg.assignee_user_id', 'Assigned User', 7004,
 1, 1, 0, 0, 0, 0, 120, NULL, 'users', NULL, 'id', 'username', NULL, 1, 1, 1),
(109, 10902, 'structure_id', 'ptg.structure_id', 'Structure', 7001,
 1, 1, 0, 0, 0, 0, 125, NULL, 'structure', NULL, 'id', 'name', NULL, 1, 1, 1),
(109, 10902, 'notes', 'ptg.notes', 'Notes', 1002,
 0, 0, 0, 0, 0, 0, 130, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10903, 'id', 'ptg.id', 'ID', 2001,
 1, 1, 0, 1, 1, 1, 900, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10903, 'owner', 'ptg.owner', 'Owner', 7004,
 1, 1, 0, 0, 1, 0, 910, NULL, 'users', NULL, 'id', 'username', NULL, 1, 1, 1),
(109, 10903, 'co_owners', 'ptg.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, NULL, 'users', NULL, 'id', 'username', NULL, 1, 1, 1),
(109, 10903, 'created_by', 'ptg.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, NULL, 'users', NULL, 'id', 'username', NULL, 1, 1, 1),
(109, 10903, 'created_at', 'ptg.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10903, 'updated_at', 'ptg.updated_at', 'Updated At', 4002,
 1, 1, 0, 0, 1, 1, 950, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(109, 10903, 'special_access', 'ptg.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 0, 960, 80, NULL, NULL, NULL, NULL, '1', 1, 1, 1),
-- Module 2109 (Helpdesk)
(2109, 210901, 'target_code', 'ptg.target_code', 'Target Code', 1001,
 1, 1, 0, 0, 1, 1, 10, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `section_id` = VALUES(`section_id`),
    `column_expression` = VALUES(`column_expression`),
    `label` = VALUES(`label`),
    `uitype_id` = VALUES(`uitype_id`),
    `sort_order` = VALUES(`sort_order`),
    `picklist_id` = VALUES(`picklist_id`),
    `relation_module` = VALUES(`relation_module`),
    `relation_table` = VALUES(`relation_table`),
    `relation_key` = VALUES(`relation_key`),
    `relation_label` = VALUES(`relation_label`),
    `default_value` = VALUES(`default_value`);
