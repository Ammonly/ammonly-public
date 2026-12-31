-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
(154, 'document_number', 'wrw.document_number', 'Number', 1005,
 1, 1, 0, 1, 0, 1, 10, 15401, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '[auto]', 'RW/2026/00001', 1, 1, 1),
(154, 'subject', 'wrw.subject', 'Subject', 1001,
 1, 1, 0, 0, 0, 0, 20, 15401, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'document_status', 'wrw.document_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 30, 15401, 422, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'draft', NULL, 1, 1, 1),
(154, 'warehouse_id', 'wrw.warehouse_id', 'Warehouse', 7001,
 1, 1, 1, 0, 0, 0, 40, 15401, NULL, 'warehouses', 't2_mod_warehouses_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'structure_id', 'wrw.structure_id', 'Internal Unit', 7001,
 1, 1, 0, 0, 0, 0, 50, 15401, NULL, 'system_structure', 't2_mod_structure_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'operation_date', 'wrw.operation_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 0, 60, 15401, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'TODAY', NULL, 1, 1, 1),
(154, 'contacts', 'wrw.id', 'Contacts', 7010,
 0, 1, 0, 0, 0, 0, 70, 15401, NULL, 'contacts', 't2_mod_contacts_records', 'id', 'last_name', NULL,
 '{"pivot_table":"t2_rel_internal_issues_contacts_records","source_fk":"internal_issue_id","target_fk":"contact_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(154, 'notes', 'wrw.notes', 'Notes', 1002,
 0, 0, 0, 0, 0, 0, 80, 15401, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 15402: System
(154, 'id', 'wrw.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 15402, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'owner', 'wrw.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 15402, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'co_owners', 'wrw.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 15402, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'created_by', 'wrw.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 15402, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'created_at', 'wrw.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 15402, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'updated_at', 'wrw.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 15402, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(154, 'is_shared', 'wrw.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 955, 15402, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '0', NULL, 1, 1, 1),
(154, 'special_access', 'wrw.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 15402, 80, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`             = VALUES(`label`),
    `column_expression` = VALUES(`column_expression`),
    `uitype_id`         = VALUES(`uitype_id`),
    `is_mandatory`      = VALUES(`is_mandatory`),
    `is_readonly`       = VALUES(`is_readonly`),
    `default_value`     = VALUES(`default_value`),
    `section_id`        = VALUES(`section_id`),
    `picklist_id`       = VALUES(`picklist_id`),
    `sort_order`        = VALUES(`sort_order`);

INSERT INTO `t2_core_line_item_field_records`
(`module_id`, `field_key`, `label`, `uitype_id`, `is_mandatory`, `is_readonly`,
 `is_system`, `sort_order`, `picklist_id`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(154, 'item_name', 'Item Name', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(154, 'unit', 'Unit', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(154, 'quantity', 'Qty', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);
