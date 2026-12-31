-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
(156, 'document_number', 'wmw.document_number', 'Number', 1005,
 1, 1, 0, 1, 0, 1, 10, 15601, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '[auto]', 'MW/2026/00001', 1, 1, 1),
(156, 'subject', 'wmw.subject', 'Subject', 1001,
 1, 1, 0, 0, 0, 0, 20, 15601, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'document_status', 'wmw.document_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 30, 15601, 422, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'draft', NULL, 1, 1, 1),
(156, 'warehouse_id', 'wmw.warehouse_id', 'Issuing Warehouse', 7001,
 1, 1, 1, 0, 0, 0, 40, 15601, NULL, 'warehouses', 't2_mod_warehouses_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'target_warehouse_id', 'wmw.target_warehouse_id', 'Target Warehouse', 7001,
 1, 1, 1, 0, 0, 0, 50, 15601, NULL, 'warehouses', 't2_mod_warehouses_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'operation_date', 'wmw.operation_date', 'Issue Date', 4001,
 1, 1, 1, 0, 0, 0, 60, 15601, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'TODAY', NULL, 1, 1, 1),
(156, 'paired_mp_id', 'wmw.paired_mp_id', 'Paired MP Document', 7001,
 1, 1, 0, 0, 0, 0, 70, 15601, NULL, 'warehouse_transfers_in',
 't2_mod_warehouse_transfers_in_records', 'id', 'document_number', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'contacts', 'wmw.id', 'Contacts', 7010,
 0, 1, 0, 0, 0, 0, 80, 15601, NULL, 'contacts', 't2_mod_contacts_records', 'id', 'last_name', NULL,
 CONCAT('{"pivot_table":"t2_rel_warehouse_transfers_out_contacts_records",',
   '"source_fk":"transfer_out_id","target_fk":"contact_id"}'),
 NULL, NULL, NULL, 1, 1, 1),
(156, 'notes', 'wmw.notes', 'Notes', 1002,
 0, 0, 0, 0, 0, 0, 90, 15601, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 15602: System
(156, 'id', 'wmw.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 15602, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'owner', 'wmw.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 15602, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'co_owners', 'wmw.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 15602, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'created_by', 'wmw.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 15602, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'created_at', 'wmw.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 15602, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'updated_at', 'wmw.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 15602, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(156, 'is_shared', 'wmw.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 955, 15602, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '0', NULL, 1, 1, 1),
(156, 'special_access', 'wmw.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 15602, 80, NULL, NULL, NULL, NULL, NULL,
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
(156, 'item_name', 'Item Name', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(156, 'unit', 'Unit', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(156, 'quantity', 'Qty', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);
