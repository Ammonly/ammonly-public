-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Document Conversion Rules (#1019) & Module Prefixes (#34) [Panel]
-- ============================================================================

INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`,
 `api_endpoint`, `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`,
 `description`, `table_name`, `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`)
VALUES
(101, 'crud', 'knowledge_base', 2, 'workspace', 'workspace.knowledge_base', 0, 'Knowledge Base', '/knowledge-base',
 '/api/v1/engine/knowledge_base/list', 'bi bi-journal-bookmark', '1.0.0', 1, 1, 1, 'list',
 'Internal and public troubleshooting articles and FAQ knowledge base',
 't2_mod_knowledge_base_records', 'kb', 'id', '[]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label`      = VALUES(`label`),
    `route_url`  = VALUES(`route_url`),
    `table_name` = VALUES(`table_name`);

INSERT INTO `t1_core_data_mapping_records`
(`source_module_id`, `target_module_id`, `source_module_name`, `target_module_name`, `action_code`,
 `duplicate_guard_field`, `copy_inventory_items`, `default_target_values_json`, `source_post_update_json`,
 `mapping_name`, `mapping_rules`, `is_active`, `special_access`, `created_by`, `owner`)
VALUES
(102, 86, 'inquiries', 'opportunities', 'convert_inquiry_to_opportunity', 'opportunity_id', 0,
 '{"opportunity_status":"verification","opportunity_type":"new_sale"}',
 '{"inquiry_status":"converted"}',
 'Inquiry to Opportunity',
 CONCAT('{"copy_inventory_items":false,"fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"}]}'),
 1, 1, 1, 1),
(103, 86, 'carts', 'opportunities', 'convert_cart_to_opportunity', 'opportunity_id', 1,
 '{"opportunity_status":"verification","opportunity_type":"new_sale"}',
 '{}',
 'Cart to Opportunity',
 CONCAT('{"copy_inventory_items":true,"fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"currency","target_field":"currency","type":"copy"},',
        '{"source_field":"grand_total","target_field":"value","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"}]}'),
 1, 1, 1, 1),
(103, 66, 'carts', 'quotes', 'convert_cart_to_quote', 'quote_id', 1,
 '{"quote_stage":"draft"}',
 '{"cart_status":"converted_quote"}',
 'Cart to Quote',
 CONCAT('{"copy_inventory_items":true,"fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"contact_id","target_field":"account_id","type":"copy"},',
        '{"source_field":"opportunity_id","target_field":"opportunity_id","type":"copy"},',
        '{"source_field":"currency","target_field":"currency","type":"copy"},',
        '{"source_field":"exchange_rate","target_field":"exchange_rate","type":"copy"},',
        '{"source_field":"subtotal","target_field":"subtotal","type":"copy"},',
        '{"source_field":"discount_total","target_field":"discount_total","type":"copy"},',
        '{"source_field":"tax_total","target_field":"tax_total","type":"copy"},',
        '{"source_field":"grand_total","target_field":"grand_total","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"}]}'),
 1, 1, 1, 1),
(103, 69, 'carts', 'orders', 'convert_cart_to_order', 'order_id', 1,
 '{"order_status":"created","order_source":"cart_conversion"}',
 '{"cart_status":"converted_order"}',
 'Cart to Order',
 CONCAT('{"copy_inventory_items":true,"fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"contact_id","target_field":"account_id","type":"copy"},',
        '{"source_field":"opportunity_id","target_field":"opportunity_id","type":"copy"},',
        '{"source_field":"currency","target_field":"currency","type":"copy"},',
        '{"source_field":"exchange_rate","target_field":"exchange_rate","type":"copy"},',
        '{"source_field":"subtotal","target_field":"subtotal","type":"copy"},',
        '{"source_field":"discount_total","target_field":"discount_total","type":"copy"},',
        '{"source_field":"tax_total","target_field":"tax_total","type":"copy"},',
        '{"source_field":"grand_total","target_field":"grand_total","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"}]}'),
 1, 1, 1, 1),
(66, 69, 'quotes', 'orders', 'convert_to_order', NULL, 1,
 '{"order_status":"created","order_source":"quote_conversion"}',
 '{"quote_stage":"accepted"}',
 'Quote to Order',
 CONCAT('{"copy_inventory_items":true,"fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"opportunity_id","target_field":"opportunity_id","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"partner_id","target_field":"partner_id","type":"copy"},',
        '{"source_field":"account_id","target_field":"account_id","type":"copy"},',
        '{"source_field":"cart_id","target_field":"cart_id","type":"copy"},',
        '{"source_field":"currency","target_field":"currency","type":"copy"},',
        '{"source_field":"exchange_rate","target_field":"exchange_rate","type":"copy"},',
        '{"source_field":"subtotal","target_field":"subtotal","type":"copy"},',
        '{"source_field":"tax_total","target_field":"tax_total","type":"copy"},',
        '{"source_field":"discount_total","target_field":"discount_total","type":"copy"},',
        '{"source_field":"grand_total","target_field":"grand_total","type":"copy"},',
        '{"source_field":"category","target_field":"category","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"}]}'),
 1, 1, 1, 1),
(86, 66, 'opportunities', 'quotes', 'convert_opportunity_to_quote', NULL, 1,
 '{"quote_stage":"draft"}',
 '{"opportunity_status":"quote"}',
 'Opportunity to Quote',
 CONCAT('{"copy_inventory_items":true,"fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"contact_id","target_field":"account_id","type":"copy"},',
        '{"source_field":"currency","target_field":"currency","type":"copy"},',
        '{"source_field":"value","target_field":"grand_total","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"}]}'),
 1, 1, 1, 1),
(50, 101, 'tickets', 'knowledge_base', 'kb_publish_from_ticket', NULL, 0,
 CONCAT('{"category":"troubleshooting","article_status":"published",',
        '"visibility_scope":"public_helpdesk","language_code":"en"}'),
 '{}',
 'Ticket to Knowledge Base Article',
 CONCAT('{"copy_inventory_items":false,"fields":[',
        '{"source_field":"subject","target_field":"title","type":"copy"},',
        '{"source_field":"description","target_field":"symptom_description","type":"copy"},',
        '{"source_field":"resolution_comment","target_field":"solution_content","type":"copy"},',
        '{"source_field":"tags","target_field":"tags","type":"copy"}]}'),
 1, 1, 1, 1),
(56, 50, 'emails', 'tickets', 'webmail_create_record', 'ticket_id', 0,
 CONCAT('{"ticket_type":"incident","ticket_status":"verification",',
        '"category":"software","priority":"p3_medium","channel":"email"}'),
 '{"link_field":"ticket_id"}',
 'Email to Service Ticket',
 CONCAT('{"prefix_field":"ticket_no","email_link_field":"ticket_id","fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"contract_id","target_field":"contract_id","type":"copy"},',
        '{"source_field":"priority","target_field":"priority","type":"copy"}]}'),
 1, 1, 1, 1),
(56, 38, 'emails', 'contacts', 'webmail_create_record', 'contact_id', 0,
 '{}',
 '{"link_field":"contact_id"}',
 'Email to Contact',
 CONCAT('{"prefix_field":"contact_no","email_link_field":"contact_id","fields":[',
        '{"source_field":"first_name","target_field":"first_name","type":"copy"},',
        '{"source_field":"last_name","target_field":"last_name","type":"copy"},',
        '{"source_field":"from_email","target_field":"email","type":"copy"},',
        '{"source_field":"phone","target_field":"phone","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"}]}'),
 1, 1, 1, 1),
(56, 39, 'emails', 'companies', 'webmail_create_record', 'company_id', 0,
 '{}',
 '{"link_field":"company_id"}',
 'Email to Company',
 CONCAT('{"prefix_field":"company_no","email_link_field":"company_id","fields":[',
        '{"source_field":"company_name","target_field":"name","type":"copy"},',
        '{"source_field":"from_email","target_field":"email","type":"copy"},',
        '{"source_field":"phone","target_field":"phone","type":"copy"}]}'),
 1, 1, 1, 1),
(56, 86, 'emails', 'opportunities', 'webmail_create_record', 'opportunity_id', 0,
 '{"opportunity_status":"verification","opportunity_type":"new_sale"}',
 '{"link_field":"opportunity_id"}',
 'Email to Opportunity',
 CONCAT('{"prefix_field":"opportunity_number","email_link_field":"opportunity_id","fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"contact_id","target_field":"contact_id","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"}]}'),
 1, 1, 1, 1),
(56, 77, 'emails', 'project_tasks', 'webmail_create_record', 'task_id', 0,
 '{"stage_id":1}',
 '{"link_field":"task_id"}',
 'Email to Project Task',
 CONCAT('{"prefix_field":"internal_number","email_link_field":"task_id","fields":[',
        '{"source_field":"subject","target_field":"task_name","type":"copy"},',
        '{"source_field":"project_id","target_field":"project_id","type":"copy"},',
        '{"source_field":"description","target_field":"description","type":"copy"}]}'),
 1, 1, 1, 1),
(69, 70, 'orders', 'invoices', 'generate_invoice_from_order', NULL, 1,
 '{"invoice_status":"draft","invoice_kind":"VAT","is_shared":0}',
 '{"invoicing_status":"invoiced"}',
 'Order to Sales Invoice (CRM)',
 CONCAT('{"copy_inventory_items":true,"polymorphic_source_link_field":"sales_document_ref","fields":[',
        '{"source_field":"id","target_field":"order_id","type":"copy"},',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"account_id","target_field":"contact_id","type":"copy"},',
        '{"source_field":"currency","target_field":"currency","type":"copy"},',
        '{"source_field":"exchange_rate","target_field":"exchange_rate","type":"copy"},',
        '{"source_field":"subtotal","target_field":"subtotal","type":"copy"},',
        '{"source_field":"discount_total","target_field":"discount_total","type":"copy"},',
        '{"source_field":"tax_total","target_field":"tax_total","type":"copy"},',
        '{"source_field":"grand_total","target_field":"grand_total","type":"copy"}]}'),
 1, 1, 1, 1),
(69, 152, 'orders', 'goods_issues', 'create_wz_from_order', NULL, 1,
 '{"document_status":"draft"}',
 '{}',
 'Order to Goods Issue (WZ)',
 CONCAT('{"copy_inventory_items":true,"polymorphic_target_link_field":"source_document_ref",',
        '"default_today_date_field":"operation_date","fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"description","target_field":"notes","type":"copy"}]}'),
 1, 1, 1, 1),
(70, 152, 'invoices', 'goods_issues', 'create_wz_from_invoice', NULL, 1,
 '{"document_status":"draft"}',
 '{}',
 'Sales Invoice to Goods Issue (WZ)',
 CONCAT('{"copy_inventory_items":true,"polymorphic_target_link_field":"source_document_ref",',
        '"default_today_date_field":"operation_date","fields":[',
        '{"source_field":"subject","target_field":"subject","type":"copy"},',
        '{"source_field":"company_id","target_field":"company_id","type":"copy"},',
        '{"source_field":"notes","target_field":"notes","type":"copy"}]}'),
 1, 1, 1, 1),
(72, 151, 'cost_invoices', 'goods_receipts', 'create_pz_from_cost_invoice', NULL, 1,
 '{"document_status":"draft"}',
 '{}',
 'Purchase Invoice to Goods Receipt (PZ)',
 CONCAT('{"copy_inventory_items":true,"default_today_date_field":"operation_date","fields":[',
        '{"source_field":"id","target_field":"cost_invoice_id","type":"copy"},',
        '{"source_field":"invoice_number","target_field":"subject","type":"copy"},',
        '{"source_field":"supplier_id","target_field":"supplier_id","type":"copy"},',
        '{"source_field":"notes","target_field":"notes","type":"copy"}]}'),
 1, 1, 1, 1),
(66, 70, 'quotes', 'invoices', 'convert_quote_to_invoice', NULL, 1,
 '{"invoice_status":"draft","invoice_kind":"VAT"}', '{}', 'Quote to VAT Invoice',
 CONCAT('{"copy_inventory_items":true,"auto_copy_matching_fields":true,',
        '"fields":[{"source_field":"id","target_field":"quote_id","type":"copy"}]}'),
 1, 1, 1, 1),
(69, 151, 'orders', 'goods_receipts', 'create_pz_from_order', NULL, 1,
 '{"document_status":"draft"}', '{}', 'Order to Goods Receipt (PZ)',
 '{"copy_inventory_items":true,"auto_copy_matching_fields":true,"default_today_date_field":"operation_date"}',
 1, 1, 1, 1),
(69, 158, 'orders', 'purchase_orders', 'create_po_from_order', NULL, 1,
 '{"po_status":"draft"}', '{}', 'Order to Purchase Order',
 CONCAT('{"copy_inventory_items":true,"auto_copy_matching_fields":true,',
        '"fields":[{"source_field":"id","target_field":"source_order_id","type":"copy"}]}'),
 1, 1, 1, 1),
(158, 151, 'purchase_orders', 'goods_receipts', 'create_pz_from_po', NULL, 1,
 '{"document_status":"draft"}', '{}', 'Purchase Order to Goods Receipt (PZ)',
 CONCAT('{"copy_inventory_items":true,"auto_copy_matching_fields":true,',
        '"fields":[{"source_field":"id","target_field":"purchase_order_id","type":"copy"}]}'),
 1, 1, 1, 1),
(158, 72, 'purchase_orders', 'cost_invoices', 'create_cost_invoice_from_po', NULL, 1,
 '{"invoice_status":"verification","invoice_kind":"VAT"}', '{}', 'Purchase Order to Cost Invoice',
 '{"copy_inventory_items":true,"auto_copy_matching_fields":true}',
 1, 1, 1, 1),
(156, 157, 'warehouse_transfers_out', 'warehouse_transfers_in', 'create_mp_from_mw', 'paired_mp_id', 1,
 '{"document_status":"draft"}', '{}', 'Inter-Warehouse Issue (MW) to Receipt (MP)',
 CONCAT('{"copy_inventory_items":true,"auto_copy_matching_fields":true,"fields":[',
        '{"source_field":"id","target_field":"paired_mw_id","type":"copy"},',
        '{"source_field":"warehouse_id","target_field":"source_warehouse_id","type":"copy"},',
        '{"source_field":"target_warehouse_id","target_field":"warehouse_id","type":"copy"}]}'),
 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `source_module_name`         = VALUES(`source_module_name`),
    `target_module_name`         = VALUES(`target_module_name`),
    `action_code`                = VALUES(`action_code`),
    `duplicate_guard_field`      = VALUES(`duplicate_guard_field`),
    `copy_inventory_items`       = VALUES(`copy_inventory_items`),
    `default_target_values_json` = VALUES(`default_target_values_json`),
    `source_post_update_json`    = VALUES(`source_post_update_json`),
    `mapping_name`               = VALUES(`mapping_name`),
    `mapping_rules`              = VALUES(`mapping_rules`),
    `is_active`                  = VALUES(`is_active`);

-- Seed all UIType 1005 & business module numbering prefixes in t1_core_prefix_records
INSERT IGNORE INTO `t1_core_prefix_records`
(`module_id`, `field_id`, `name`, `prefix`, `postfix`, `pattern`,
 `leading_zeros`, `start_number`, `current_number`, `step`,
 `reset_frequency`, `is_active`, `status`, `special_access`, `created_by`, `owner`)
SELECT
    f.`module_id`,
    f.`id`,
    f.`label`,
    CASE m.`name`
        WHEN 'tickets' THEN 'T'
        WHEN 'contracts' THEN 'K'
        WHEN 'quotes' THEN 'O'
        WHEN 'orders' THEN 'Z'
        WHEN 'invoices' THEN 'INV'
        WHEN 'cost_invoices' THEN 'CINV'
        WHEN 'opportunities' THEN 'S'
        WHEN 'inquiries' THEN 'INQ'
        WHEN 'carts' THEN 'CRT'
        WHEN 'reviews' THEN 'REV'
        WHEN 'campaigns' THEN 'CMP'
        WHEN 'products' THEN 'PR'
        WHEN 'services' THEN 'US'
        WHEN 'digitals' THEN 'CY'
        WHEN 'sold_items' THEN 'SI'
        WHEN 'projects' THEN 'PJ'
        WHEN 'project_stages' THEN 'ET'
        WHEN 'project_tasks' THEN 'ZD'
        WHEN 'documents' THEN 'D'
        WHEN 'companies' THEN 'F'
        WHEN 'contacts' THEN 'KT'
        WHEN 'partners' THEN 'PT'
        WHEN 'work_time' THEN 'WT'
        WHEN 'knowledge_base' THEN 'KB'
        WHEN 'goods_receipts' THEN 'PZ'
        WHEN 'goods_issues' THEN 'WZ'
        WHEN 'internal_receipts' THEN 'PW'
        WHEN 'internal_issues' THEN 'RW'
        WHEN 'warehouse_returns' THEN 'ZW'
        WHEN 'warehouse_transfers_out' THEN 'MW'
        WHEN 'warehouse_transfers_in' THEN 'MP'
        WHEN 'purchase_orders' THEN 'PO'
        ELSE UPPER(LEFT(m.`name`, 2))
    END,
    '',
    CASE
        WHEN m.`name` IN ('inquiries', 'reviews') THEN '{PREFIX}-{NUMBER}'
        WHEN m.`name` = 'invoices' THEN '{PREFIX}/{picklist:buyer_entity_type}/{NUMBER}'
        WHEN m.`name` IN (
            'goods_receipts', 'goods_issues', 'internal_receipts', 'internal_issues',
            'warehouse_returns', 'warehouse_transfers_out', 'warehouse_transfers_in', 'purchase_orders'
        ) THEN '{PREFIX}/{YYYY}/{NUMBER}'
        ELSE '{PREFIX}{NUMBER}'
    END,
    5, 1, 1, 1, 'never', 1, 'active', 1, 1, 1
FROM `t1_core_field_records` f
INNER JOIN `t1_core_module_records` m ON m.`id` = f.`module_id`
WHERE f.`uitype_id` = 1005
   OR (m.`name` = 'project_tasks' AND f.`field_key` = 'internal_number')
   OR (m.`name` IN ('contacts', 'companies', 'partners', 'projects', 'project_stages', 'documents')
       AND f.`field_key` = 'id');
