-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
(155, 'document_number', 'wzw.document_number', 'Number', 1005,
 1, 1, 0, 1, 0, 1, 10, 15501, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '[auto]', 'ZW/2026/00001', 1, 1, 1),
(155, 'subject', 'wzw.subject', 'Subject', 1001,
 1, 1, 0, 0, 0, 0, 20, 15501, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'document_status', 'wzw.document_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 30, 15501, 422, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'draft', NULL, 1, 1, 1),
(155, 'company_id', 'wzw.company_id', 'Returning Party', 7001,
 1, 1, 0, 0, 0, 0, 40, 15501, NULL, 'companies', 't2_mod_companies_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'warehouse_id', 'wzw.warehouse_id', 'Warehouse', 7001,
 1, 1, 1, 0, 0, 0, 50, 15501, NULL, 'warehouses', 't2_mod_warehouses_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'operation_date', 'wzw.operation_date', 'Receipt Date', 4001,
 1, 1, 1, 0, 0, 0, 60, 15501, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'TODAY', NULL, 1, 1, 1),
(155, 'source_issue_ref', 'wzw.source_issue_ref', 'Source Issue (WZ / RW)', 7008,
 1, 1, 0, 0, 0, 0, 70, 15501, NULL, '["goods_issues","internal_issues"]', NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'contacts', 'wzw.id', 'Contacts', 7010,
 0, 1, 0, 0, 0, 0, 80, 15501, NULL, 'contacts', 't2_mod_contacts_records', 'id', 'last_name', NULL,
 CONCAT('{"pivot_table":"t2_rel_warehouse_returns_contacts_records",',
   '"source_fk":"warehouse_return_id","target_fk":"contact_id"}'),
 NULL, NULL, NULL, 1, 1, 1),
(155, 'notes', 'wzw.notes', 'Notes', 1002,
 0, 0, 0, 0, 0, 0, 90, 15501, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 15502: System
(155, 'id', 'wzw.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 15502, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'owner', 'wzw.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 15502, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'co_owners', 'wzw.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 15502, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'created_by', 'wzw.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 15502, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'created_at', 'wzw.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 15502, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'updated_at', 'wzw.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 15502, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(155, 'is_shared', 'wzw.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 955, 15502, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '0', NULL, 1, 1, 1),
(155, 'special_access', 'wzw.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 15502, 80, NULL, NULL, NULL, NULL, NULL,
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
(155, 'item_name', 'Item Name', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(155, 'unit', 'Unit', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(155, 'quantity', 'Qty', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);
