-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
(152, 'document_number', 'wwz.document_number', 'Number', 1005,
 1, 1, 0, 1, 0, 1, 10, 15201, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '[auto]', 'WZ/2026/00001', 1, 1, 1),
(152, 'subject', 'wwz.subject', 'Subject', 1001,
 1, 1, 0, 0, 0, 0, 20, 15201, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'document_status', 'wwz.document_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 30, 15201, 422, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'draft', NULL, 1, 1, 1),
(152, 'warehouse_id', 'wwz.warehouse_id', 'Warehouse', 7001,
 1, 1, 1, 0, 0, 0, 40, 15201, NULL, 'warehouses', 't2_mod_warehouses_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'company_id', 'wwz.company_id', 'Customer', 7001,
 1, 1, 0, 0, 0, 0, 50, 15201, NULL, 'companies', 't2_mod_companies_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'operation_date', 'wwz.operation_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 0, 60, 15201, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'TODAY', NULL, 1, 1, 1),
(152, 'source_document_ref', 'wwz.source_document_ref', 'Source Order / Invoice', 7008,
 1, 1, 0, 0, 0, 0, 70, 15201, NULL, '["orders","invoices"]', NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'contacts', 'wwz.id', 'Contacts', 7010,
 0, 1, 0, 0, 0, 0, 80, 15201, NULL, 'contacts', 't2_mod_contacts_records', 'id', 'last_name', NULL,
 '{"pivot_table":"t2_rel_goods_issues_contacts_records","source_fk":"goods_issue_id","target_fk":"contact_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(152, 'notes', 'wwz.notes', 'Notes', 1002,
 0, 0, 0, 0, 0, 0, 90, 15201, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 15202: System
(152, 'id', 'wwz.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 15202, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'owner', 'wwz.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 15202, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'co_owners', 'wwz.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 15202, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'created_by', 'wwz.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 15202, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'created_at', 'wwz.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 15202, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'updated_at', 'wwz.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 15202, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(152, 'is_shared', 'wwz.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 955, 15202, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '0', NULL, 1, 1, 1),
(152, 'special_access', 'wwz.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 15202, 80, NULL, NULL, NULL, NULL, NULL,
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
(152, 'item_name', 'Item Name', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(152, 'unit', 'Unit', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(152, 'quantity', 'Qty', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);
