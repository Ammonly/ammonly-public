-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Module Capabilities, Assets & Field Title Flags (CRM Tier 3)
-- ============================================================================

UPDATE `t2_core_module_records`
SET `has_nested_set` = 1
WHERE `name` IN ('categories', 'warehouses');

UPDATE `t2_core_module_records`
SET `has_tree` = 1
WHERE `name` = 'warehouses';

UPDATE `t2_core_module_records`
SET `has_line_items` = 1,
    `has_kanban` = 1,
    `kanban_field_name` = 'document_status',
    `kanban_config_json` = '{"status_col":"document_status","name_col":"document_number","picklist_id":422}'
WHERE `name` IN (
    'goods_receipts', 'goods_issues', 'internal_receipts', 'internal_issues',
    'warehouse_returns', 'warehouse_transfers_out', 'warehouse_transfers_in'
);

UPDATE `t2_core_module_records`
SET `has_line_items` = 1,
    `has_kanban` = 1,
    `kanban_field_name` = 'po_status',
    `kanban_config_json` = '{"status_col":"po_status","name_col":"po_number","picklist_id":423}'
WHERE `name` = 'purchase_orders';

UPDATE `t2_core_module_records`
SET `has_email_thread` = 1
WHERE `name` IN ('tickets', 'contacts', 'companies');

UPDATE `t2_core_module_records`
SET `default_create_mode` = 'standard',
    `assets_json` = CONCAT(
        '{"grid_scripts":["/assets/engine/documents/document-folders-tree-render.js",',
        '"/assets/engine/documents/document-folders-tree.js"]}'
    )
WHERE `name` = 'documents';

UPDATE `t2_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'ticket_status',
    `kanban_config_json` = '{"status_col":"ticket_status","name_col":"subject","picklist_id":61}'
WHERE `name` = 'tickets';

UPDATE `t2_core_module_records`
SET `has_kanban` = 1,
    `has_gantt` = 1,
    `kanban_field_name` = 'project_status',
    `kanban_config_json` = '{"status_col":"project_status","name_col":"project_name","picklist_id":110}'
WHERE `name` = 'projects';

UPDATE `t2_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'stage_status',
    `kanban_config_json` = '{"status_col":"stage_status","name_col":"stage_name","picklist_id":113}'
WHERE `name` = 'project_stages';

UPDATE `t2_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'task_status',
    `kanban_config_json` = '{"status_col":"task_status","name_col":"task_name","picklist_id":116}'
WHERE `name` = 'project_tasks';

UPDATE `t2_core_module_records`
SET `kanban_config_json` = '{"status_col":"opportunity_status","name_col":"name","picklist_id":120}'
WHERE `name` = 'opportunities';

UPDATE `t2_core_module_records`
SET `kanban_config_json` = '{"status_col":"inquiry_status","name_col":"subject"}'
WHERE `name` = 'inquiries';

UPDATE `t2_core_module_records`
SET `kanban_config_json` = '{"status_col":"cart_status","name_col":"cart_number"}'
WHERE `name` = 'carts';

UPDATE `t2_core_module_records`
SET `kanban_config_json` = '{"status_col":"review_status","name_col":"title","picklist_id":246}'
WHERE `name` = 'reviews';

UPDATE `t2_core_module_records`
SET `kanban_config_json` = '{"status_col":"campaign_status","name_col":"name","picklist_id":1052}',
    `calendar_config_json` = '{"title_col":"name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'campaigns';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = CONCAT(
    '{"title_col":"subject","start_col":"start_date","end_col":"end_date",',
    '"all_day_col":"is_all_day","supports_invite":true}'
)
WHERE `name` = 'calendar';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"subject","start_col":"start_time","end_col":"end_time"}'
WHERE `name` = 'work_time';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"project_name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'projects';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"stage_name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'project_stages';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"task_name","start_col":"start_date","end_col":"due_date"}'
WHERE `name` = 'project_tasks';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"subject","start_col":"created_at","end_col":"due_date"}'
WHERE `name` = 'tickets';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"contract_name","start_col":"start_date","end_col":"end_date"}'
WHERE `name` = 'contracts';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"name","start_col":"created_at","end_col":"end_date"}'
WHERE `name` = 'opportunities';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"subject","start_col":"issue_date","end_col":"valid_until"}'
WHERE `name` = 'quotes';

UPDATE `t2_core_module_records`
SET `calendar_config_json` = '{"title_col":"order_number","start_col":"order_date","end_col":"due_date"}'
WHERE `name` = 'orders';

UPDATE `t2_core_module_records`
SET `geocoding_config_json` = CONCAT(
    '{"enabled":true,"supports_map_link":true,"supports_bulk_map":true,"supports_bulk_trip":true}'
)
WHERE `name` IN ('companies', 'partners', 'contacts', 'warehouses');

UPDATE `t2_core_module_records`
SET `assets_json` = CONCAT(
    '{"detail_styles":["/assets/engine/gantt/ammonly-gantt.css"],',
    '"detail_scripts":["/assets/engine/gantt/ammonly-gantt-renderers.js",',
    '"/assets/engine/gantt/ammonly-gantt.js"]}'
)
WHERE `name` IN ('projects', 'project_stages');

UPDATE `t2_core_module_records`
SET `assets_json` = CONCAT(
    '{"detail_styles":["/assets/css/email-preview.css"],',
    '"detail_scripts":["/assets/engine/mail/email-viewer-preview.js"]}'
)
WHERE `name` IN ('webmail', 'emails');

UPDATE `t2_core_field_records`
SET `is_title` = 1
WHERE `field_key` IN (
    'name', 'subject', 'title', 'username', 'last_name', 'contract_name',
    'project_name', 'stage_name', 'task_name', 'product_name', 'service_name',
    'digital_name', 'sold_item_name', 'order_number', 'quote_number', 'document_number',
    'cart_number', 'category_name', 'inquiry_number', 'review_number', 'login_identifier', 'company_name'
) AND `is_system` = 0;

UPDATE `t2_core_field_records`
SET `is_subtitle` = 1
WHERE `field_key` IN (
    'first_name', 'ticket_no', 'contract_no', 'campaign_no',
    'tax_identifier', 'code', 'warehouse_code', 'po_number', 'sku', 'slug'
)
  AND `is_system` = 0;
