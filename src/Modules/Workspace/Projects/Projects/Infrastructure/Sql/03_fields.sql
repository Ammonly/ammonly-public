-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Projects - Fields (Module 75)
-- ============================================================================

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 7501: Basic Information
(75, 'project_name', 'prj.project_name', 'Name', 1001,
 1, 1, 1, 0, 0, 0, 10, 7501, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Enter project name',
 1, 1, 1),
(75, 'project_type', 'prj.project_type', 'Type', 6001,
 1, 1, 0, 0, 0, 0, 20, 7501, 111, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'implementation', NULL,
 1, 1, 1),
(75, 'project_status', 'prj.project_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 30, 7501, 110, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'planned', NULL,
 1, 1, 1),
(75, 'tags', 'prj.tags', 'Tags', 6013,
 0, 1, 0, 0, 0, 0, 32, 7501, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Select or type a new tag...',
 1, 1, 1),
(75, 'start_date', 'prj.start_date', 'Start Time', 4001,
 1, 1, 0, 0, 0, 0, 50, 7501, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'target_end_date', 'prj.target_end_date', 'Deadline', 4001,
 1, 1, 0, 0, 0, 0, 60, 7501, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'actual_end_date', 'prj.actual_end_date', 'Deadline', 4001,
 1, 1, 0, 0, 0, 0, 70, 7501, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'relation_ref', 'prj.relation_ref', 'Company or Contact', 7008,
 1, 1, 0, 0, 0, 0, 75, 7501, NULL, '["companies","partners","contacts"]',
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'Search phrase...',
 1, 1, 1),
(75, 'contract_id', 'prj.contract_id', 'Contract', 7001,
 1, 1, 0, 0, 0, 0, 76, 7501, NULL, 'contracts',
 't2_mod_contracts_records', 'id', 'contract_name', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'opportunity_id', 'prj.opportunity_id', 'Opportunity', 7001,
 1, 1, 0, 0, 0, 0, 77, 7501, NULL, 'opportunities',
 't2_mod_opportunities_records', 'id', 'subject', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 7502: Planning & Metrics
(75, 'estimated_budget', 'prj.estimated_budget', 'Planned Budget', 3001,
 1, 1, 0, 0, 0, 0, 35, 7502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0.00',
 1, 1, 1),
(75, 'priority', 'prj.priority', 'Priority', 6001,
 1, 1, 0, 0, 0, 0, 40, 7502, 112, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'normal', NULL,
 1, 1, 1),
(75, 'parent_id', 'prj.parent_id', 'Parent', 7001,
 1, 1, 0, 0, 0, 0, 45, 7502, NULL, 'projects',
 't2_mod_projects_records', 'id', 'project_name', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'project_address', 'prj.project_address', 'Execution Address', 1001,
 1, 1, 0, 0, 0, 0, 48, 7502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'progress', 'prj.progress', 'Progress (%)', 2001,
 1, 1, 0, 0, 0, 0, 80, 7502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', '0-100',
 1, 1, 1),
(75, 'estimated_hours', 'prj.estimated_hours', 'Planned Time (h)', 2002,
 1, 1, 0, 0, 0, 0, 90, 7502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL,
 1, 1, 1),
(75, 'actual_hours', 'prj.actual_hours', 'Actual Time (h)', 2002,
 1, 1, 0, 0, 0, 1, 100, 7502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0.00', NULL,
 1, 1, 1),
(75, 'color', 'prj.color', 'Color', 6005,
 0, 0, 0, 0, 0, 0, 110, 7502, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, 'primary', NULL,
 1, 1, 1),

-- Section 7503: Description
(75, 'description', 'prj.description', 'Description', 1002,
 0, 0, 0, 0, 0, 0, 120, 7503, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),

-- Section 7504: System Fields
(75, 'id', 'prj.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 7504, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'is_favorite', 'is_favorite', 'Favorite', 5002,
 1, 1, 0, 0, 1, 1, 905, 7504, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL,
 1, 1, 1),
(75, 'is_pinned', 'prj.is_pinned', 'Pinned', 5003,
 1, 1, 0, 0, 0, 0, 906, 7504, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '0', NULL,
 1, 1, 1),
(75, 'owner', 'prj.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 7504, NULL, 'system_users',
 't2_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'co_owners', 'prj.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 7504, NULL, 'system_users',
 't2_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'created_by', 'prj.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 7504, NULL, 'system_users',
 't2_mod_users_records', 'id', 'username', NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'created_at', 'prj.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 7504, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'updated_at', 'prj.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 7504, NULL, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
 1, 1, 1),
(75, 'special_access', 'prj.special_access', 'Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 7504, 80, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, '1', NULL,
 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `section_id` = VALUES(`section_id`);

-- Kanban Summary Fields
UPDATE `t1_core_field_records`
SET `is_summary` = 1
WHERE `module_id` = 75 AND `field_key` IN (
    'project_name', 'priority', 'progress', 'relation_ref', 'target_end_date', 'owner'
);

UPDATE `t1_core_field_records`
SET `is_global_search` = 1
WHERE `module_id` = 75
  AND `field_key` IN ('project_name', 'project_address', 'tags');
