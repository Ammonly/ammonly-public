-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
(151, 'document_number', 'wpz.document_number', 'Number', 1005,
 1, 1, 0, 1, 0, 1, 10, 15101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '[auto]', 'PZ/2026/00001', 1, 1, 1),
(151, 'subject', 'wpz.subject', 'Subject', 1001,
 1, 1, 0, 0, 0, 0, 20, 15101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'document_status', 'wpz.document_status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 30, 15101, 422, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'draft', NULL, 1, 1, 1),
(151, 'supplier_id', 'wpz.supplier_id', 'Supplier', 7001,
 1, 1, 0, 0, 0, 0, 40, 15101, NULL, 'suppliers', 't2_mod_suppliers_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'warehouse_id', 'wpz.warehouse_id', 'Warehouse', 7001,
 1, 1, 1, 0, 0, 0, 50, 15101, NULL, 'warehouses', 't2_mod_warehouses_records', 'id', 'name', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'operation_date', 'wpz.operation_date', 'Receipt Date', 4001,
 1, 1, 1, 0, 0, 0, 60, 15101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'TODAY', NULL, 1, 1, 1),
(151, 'purchase_order_id', 'wpz.purchase_order_id', 'Purchase Order', 7001,
 1, 1, 0, 0, 0, 0, 65, 15101, NULL, 'purchase_orders', 't2_mod_purchase_orders_records', 'id', 'po_number', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'cost_invoice_id', 'wpz.cost_invoice_id', 'Purchase Invoice', 7001,
 1, 1, 0, 0, 0, 0, 70, 15101, NULL, 'cost_invoices', 't2_mod_cost_invoices_records', 'id', 'invoice_number', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'contacts', 'wpz.id', 'Contacts', 7010,
 0, 1, 0, 0, 0, 0, 80, 15101, NULL, 'contacts', 't2_mod_contacts_records', 'id', 'last_name', NULL,
 '{"pivot_table":"t2_rel_goods_receipts_contacts_records","source_fk":"goods_receipt_id","target_fk":"contact_id"}',
 NULL, NULL, NULL, 1, 1, 1),
(151, 'notes', 'wpz.notes', 'Notes', 1002,
 0, 0, 0, 0, 0, 0, 90, 15101, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),

-- Section 15102: System
(151, 'id', 'wpz.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 900, 15102, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'owner', 'wpz.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 910, 15102, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'co_owners', 'wpz.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 920, 15102, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'created_by', 'wpz.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 930, 15102, NULL, 'users', 't2_mod_users_records', 'id', 'username', NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'created_at', 'wpz.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 15102, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'updated_at', 'wpz.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 15102, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(151, 'is_shared', 'wpz.is_shared', 'Shared', 5001,
 1, 1, 0, 0, 1, 0, 955, 15102, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '0', NULL, 1, 1, 1),
(151, 'special_access', 'wpz.special_access', 'Special Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 15102, 80, NULL, NULL, NULL, NULL, NULL,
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
(151, 'item_name', 'Item Name', 1001, 1, 0, 1, 10, NULL, 'active', 1, 1, 1),
(151, 'unit', 'Unit', 1001, 1, 0, 1, 20, NULL, 'active', 1, 1, 1),
(151, 'quantity', 'Qty', 2002, 1, 0, 1, 30, NULL, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`);
