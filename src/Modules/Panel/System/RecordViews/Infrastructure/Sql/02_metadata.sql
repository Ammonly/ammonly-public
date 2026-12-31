-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/RecordViews (#1083) - Metadata, Picklists & Core Views
-- ============================================================================

-- 1. Register Module in t1_core_module_records
INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `has_tree`, `default_view`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `created_by`, `owner`)
VALUES
(1083, 'crud', 'system_record_views', 'Record Views', '/system/record-views',
 '/api/v1/engine/system_record_views/list', 'bi bi-columns-gap', '1.0.0', 1, 1, 0, 0, 'list',
 'Declarative and custom workspace views for single-record detail pages',
 't1_core_record_view_records', 'rvw', 'id', '[1]', 1, 'panel', 'panel.record_views', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `has_list` = VALUES(`has_list`),
 `has_grid` = VALUES(`has_grid`),
 `has_tree` = VALUES(`has_tree`),
 `default_view` = VALUES(`default_view`),
 `table_name` = VALUES(`table_name`),
 `route_url` = VALUES(`route_url`);

-- 2. Picklist for Record View Kind (Picklist #169)
INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(169, 1083, 'record_view_kind', 'Record View Kind', 'Declarative preset vs custom domain workspace', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(16901, 169, 'preset', 'Preset Layout (Zero-Code)', 10, 'primary', 'bi bi-grid-1x2',    1, 1, 1, 1),
(16902, 169, 'custom', 'Custom Domain Workspace',   20, 'purple',  'bi bi-sliders2',     0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- 3. Sections for Module 1083
INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`,
 `is_default`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(108301, 1083, 'basic',  'View Definition',        'bi bi-columns-gap', 10, 1, 1, 0, 1, 1),
(108302, 1083, 'rules',  'Layout & Access Rules',  'bi bi-sliders2',    20, 1, 1, 0, 1, 1),
(108303, 1083, 'system', 'System',                 'bi bi-gear',        30, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `sort_order` = VALUES(`sort_order`);

-- 4. Fields for Module 1083
INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `default_value`, `placeholder`,
 `description`, `special_access`, `created_by`, `owner`)
VALUES
(1083, 'id', 'rvw.id', 'ID', 2001, 1, 1, 0, 0, 1, 1, 10, 108303, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1083, 'view_code', 'rvw.view_code', 'View Code', 1001, 1, 1, 1, 1, 0, 0, 20, 108301, NULL,
 NULL, NULL, NULL, NULL, NULL, 'WF_CONFIG_VIEW', NULL, 1, 1, 1),
(1083, 'target_module', 'rvw.target_module', 'Target Module', 7003, 1, 1, 1, 0, 0, 0, 30, 108301, NULL,
 'system_modules', 't1_core_module_records', 'name', 'label', 'opportunities', NULL, NULL, 1, 1, 1),
(1083, 'slug', 'rvw.slug', 'Slug', 1001, 1, 1, 1, 0, 0, 0, 40, 108301, NULL,
 NULL, NULL, NULL, NULL, 'default', 'process', NULL, 1, 1, 1),
(1083, 'label', 'rvw.label', 'Label', 1001, 1, 1, 1, 0, 0, 0, 50, 108301, NULL,
 NULL, NULL, NULL, NULL, NULL, 'Sales Process', NULL, 1, 1, 1),
(1083, 'icon_class', 'rvw.icon_class', 'Icon', 6002, 0, 0, 0, 0, 0, 0, 60, 108301, NULL,
 NULL, NULL, NULL, NULL, 'bi bi-columns-gap', NULL, NULL, 1, 1, 1),
(1083, 'view_kind', 'rvw.view_kind', 'View Kind', 6001, 1, 1, 1, 0, 0, 0, 70, 108301, 169,
 NULL, NULL, NULL, NULL, 'preset', NULL, NULL, 1, 1, 1),
(1083, 'provider_key', 'rvw.provider_key', 'Workspace Provider Key', 1001, 1, 1, 0, 0, 0, 0, 80, 108302, NULL,
 NULL, NULL, NULL, NULL, NULL, 'workflow_configuration',
 'Registered workspace providers: embedded_kanban, embedded_calendar, workflow_configuration, access_configuration',
 1, 1, 1),
(1083, 'template_path', 'rvw.template_path', 'Custom Template Path', 1001, 1, 1, 0, 0, 0, 0, 85, 108302, NULL,
 NULL, NULL, NULL, NULL, NULL, 'record_views/custom_workspace.html.twig',
 'Optional custom Twig template path override when view_kind is custom', 1, 1, 1),
(1083, 'required_action', 'rvw.required_action', 'Required Action', 1001, 1, 1, 0, 0, 0, 0, 90, 108302, NULL,
 NULL, NULL, NULL, NULL, NULL, 'view', NULL, 1, 1, 1),
(1083, 'is_default', 'rvw.is_default', 'Default View', 5001, 1, 1, 0, 0, 0, 0, 100, 108301, NULL,
 NULL, NULL, NULL, NULL, '0', NULL, NULL, 1, 1, 1),
(1083, 'sort_order', 'rvw.sort_order', 'Sort Order', 2001, 1, 1, 0, 0, 0, 0, 120, 108301, NULL,
 NULL, NULL, NULL, NULL, '10', NULL, NULL, 1, 1, 1),
(1083, 'config_json', 'rvw.config_json', 'Preset Configuration (JSON)', 8002, 0, 0, 0, 0, 0, 0, 130, 108302, NULL,
 NULL, NULL, NULL, NULL, '{}', NULL, NULL, 1, 1, 1),
(1083, 'visibility_conditions', 'rvw.visibility_conditions', 'Visibility Conditions', 8002,
 0, 0, 0, 0, 0, 0, 140, 108302, NULL, NULL, NULL, NULL, NULL, '[]', NULL, NULL, 1, 1, 1),
(1083, 'view_access', 'rvw.view_access', 'Visibility Access', 6015,
 1, 1, 0, 0, 0, 0, 142, 108302, 1280, NULL, NULL, NULL, NULL, 'authenticated', NULL, NULL, 1, 1, 1),
(1083, 'allowed_profile_ids', 'rvw.allowed_profile_ids', 'Allowed Permission Profiles', 7005,
 0, 1, 0, 0, 0, 0, 144, 108302, NULL, 'system_profiles', 't1_mod_profiles_records', 'id', 'name',
 NULL, NULL, NULL, 1, 1, 1),
(1083, 'allowed_access_ids', 'rvw.allowed_access_ids', 'Allowed Access Policies', 7005,
 0, 1, 0, 0, 0, 0, 146, 108302, NULL, 'system_access', 't1_mod_access_records', 'id', 'name',
 NULL, NULL, NULL, 1, 1, 1),
(1083, 'description', 'rvw.description', 'Description', 1002, 0, 1, 0, 0, 0, 0, 150, 108301, NULL,
 NULL, NULL, NULL, NULL, NULL, NULL, NULL, 1, 1, 1),
(1083, 'special_access', 'rvw.special_access', 'Lifecycle Status', 6010, 1, 1, 0, 0, 1, 0, 960, 108303, 80,
 NULL, NULL, NULL, NULL, '1', NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `sort_order` = VALUES(`sort_order`),
 `section_id` = VALUES(`section_id`),
 `placeholder` = VALUES(`placeholder`),
 `description` = VALUES(`description`);

-- 5. Default Filter for Module 1083
INSERT INTO `t1_core_filter_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `special_access`, `created_by`, `owner`)
VALUES
(1083, 1083, 'all', 'All Record Views', 'bi bi-columns-gap',
 CONCAT('["view_code","target_module","slug","label","view_kind","provider_key",',
        '"template_path","is_default","sort_order","special_access"]'),
 'sort_order', 'ASC', 25, 1, 1, 'public', NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `visible_fields` = VALUES(`visible_fields`),
 `default_sort` = VALUES(`default_sort`),
 `default_order` = VALUES(`default_order`);

-- 6. Baseline System Record Views (Panel Canonical; Replicated Across Tiers by TierPhysicalTableSynchronizer)
DELETE FROM `t1_core_record_view_records`
WHERE `view_code` IN (
    'OPP_SALES_PROCESS', 'OPP_FULL_CARD', 'COMP_RECORD_DETAILS', 'CONT_RECORD_DETAILS',
    'TCK_RECORD_DETAILS', 'PRJ_RECORD_DETAILS', 'COMP_FINANCE_360', 'CONT_FINANCE_360', 'SUP_FINANCE_360'
);

INSERT INTO `t1_core_record_view_records`
(`id`, `view_code`, `target_module`, `slug`, `label`, `icon_class`, `view_kind`, `provider_key`,
 `config_json`, `is_default`, `sort_order`, `description`, `special_access`, `created_by`, `owner`)
VALUES
(1, 'WF_CONFIGURATION', 'workflows', 'configuration', 'Workflow DAG View', 'bi bi-diagram-3-fill',
 'custom', 'workflow_configuration', NULL, 1, 10,
 'Interactive workflow DAG editor, summary, execution mode, and live run monitor', 1, 1, 1),
(2, 'WF_RECORD_DETAILS', 'workflows', 'summary_360', 'Record Card', 'bi bi-file-earmark-text',
 'custom', 'record_360_workspace', '{}', 0, 20,
 'Unified 360-degree record overview, audit history, and metadata card', 1, 1, 1),
(5, 'OPP_360_SUMMARY', 'opportunities', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["quotes","orders","projects"],"status_field":"opportunity_status","amount_field":"value"}',
 1, 5, 'Unified 360-degree sales workspace with relation portfolio, tasks, and activity stream', 1, 1, 1),
(6, 'COMP_360_SUMMARY', 'companies', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 CONCAT(
   '{"rollup_relations":["opportunities","tickets","projects","contacts","invoices","orders","quotes"],',
   '"status_field":"status"}'
 ),
 1, 5, 'Unified 360-degree customer account workspace aggregating deals, finance, support, and timeline', 1, 1, 1),
(8, 'CONT_360_SUMMARY', 'contacts', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["opportunities","tickets","invoices","orders"],"status_field":"status"}',
 1, 5, 'Unified 360-degree contact workspace with linked organizations, deals, and timeline', 1, 1, 1),
(10, 'TCK_360_SUMMARY', 'tickets', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["tickets","work_time"],"status_field":"ticket_status","hours_field":"spent_hours"}',
 1, 5, 'Unified 360-degree support ticket workspace with SLA metrics, work time, and timeline', 1, 1, 1),
(12, 'PRJ_360_SUMMARY', 'projects', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 CONCAT(
   '{"rollup_relations":["project_stages","project_tasks"],',
   '"status_field":"project_status","amount_field":"estimated_budget"}'
 ),
 1, 5, 'Unified 360-degree project delivery workspace with stages, tasks, work time, and timeline', 1, 1, 1),
(16, 'SUP_360_SUMMARY', 'suppliers', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["cost_invoices","invoice_payments","contracts"],"status_field":"status"}',
 1, 5, 'Unified 360-degree supplier workspace aggregating purchases, settlements, and timeline', 1, 1, 1),
(18, 'PTN_360_SUMMARY', 'partners', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["opportunities","contracts","contacts"],"status_field":"status"}',
 1, 5, 'Unified 360-degree partner workspace aggregating channel deals, contracts, and timeline', 1, 1, 1),
(19, 'CTR_360_SUMMARY', 'contracts', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["tickets","invoices","work_time"],"status_field":"contract_status","amount_field":"value"}',
 1, 5, 'Unified 360-degree contract workspace with SLA tickets, billing, and timeline', 1, 1, 1),
(20, 'QUO_360_SUMMARY', 'quotes', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["orders"],"status_field":"quote_stage","amount_field":"grand_total"}',
 1, 5, 'Unified 360-degree commercial quote workspace with line items, conversions, and timeline', 1, 1, 1),
(21, 'ORD_360_SUMMARY', 'orders', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["invoices","invoice_payments"],"status_field":"order_status","amount_field":"grand_total"}',
 1, 5, 'Unified 360-degree sales order workspace with line items, fulfillment, and timeline', 1, 1, 1),
(22, 'INV_360_SUMMARY', 'invoices', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["invoice_payments"],"status_field":"invoice_status","amount_field":"grand_total"}',
 1, 5, 'Unified 360-degree sales invoice workspace with line items, settlements, and timeline', 1, 1, 1),
(23, 'CINV_360_SUMMARY', 'cost_invoices', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["invoice_payments"],"status_field":"invoice_status","amount_field":"grand_total"}',
 1, 5, 'Unified 360-degree purchase invoice workspace with line items, settlements, and timeline', 1, 1, 1),
(24, 'PRO_360_SUMMARY', 'proforma_invoices', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["invoices","invoice_payments"],"status_field":"proforma_status","amount_field":"grand_total"}',
 1, 5, 'Unified 360-degree proforma workspace with line items, conversions, and timeline', 1, 1, 1),
(25, 'IPAY_360_SUMMARY', 'invoice_payments', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 CONCAT(
   '{"rollup_relations":["invoices","cost_invoices","proforma_invoices"],',
   '"status_field":"status","amount_field":"amount"}'
 ),
 1, 5, 'Unified 360-degree payment settlement workspace with allocated documents and timeline', 1, 1, 1),
(26, 'CMPG_360_SUMMARY', 'campaigns', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"rollup_relations":["opportunities","newsletter"],"status_field":"campaign_status","amount_field":"budget"}',
 1, 5, 'Unified 360-degree marketing campaign workspace with audience, ROI, and timeline', 1, 1, 1),
(27, 'INQ_360_SUMMARY', 'inquiries', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"status_field":"inquiry_status"}',
 1, 5, 'Unified 360-degree customer inquiry workspace with Q&A thread and timeline', 1, 1, 1),
(28, 'CRT_360_SUMMARY', 'carts', 'summary_360', '360° View', 'bi bi-bullseye',
 'custom', 'record_360_workspace',
 '{"status_field":"cart_status","amount_field":"grand_total"}',
 1, 5, 'Unified 360-degree shopping cart workspace with line items, conversions, and timeline', 1, 1, 1),
(29, 'ACC_CONFIGURATION', 'system_access', 'configuration', 'Data Access Management', 'bi bi-shield-lock-fill',
 'custom', 'access_configuration', NULL, 1, 10,
 'Dedicated module access level matrix and declarative record sharing rules console', 1, 1, 1),
(30, 'ACC_RECORD_DETAILS', 'system_access', 'details', 'Record Details', 'bi bi-card-list',
 'preset', NULL, '{}', 0, 20,
 'Standard access definition record metadata and ownership details', 1, 1, 1)
ON DUPLICATE KEY UPDATE
 `slug` = VALUES(`slug`),
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `view_kind` = VALUES(`view_kind`),
 `provider_key` = VALUES(`provider_key`),
 `config_json` = VALUES(`config_json`),
 `is_default` = VALUES(`is_default`),
 `sort_order` = VALUES(`sort_order`),
 `description` = VALUES(`description`);
