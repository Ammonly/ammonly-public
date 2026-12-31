-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Pdf - Templates & Metadata
-- ============================================================================
-- Module 60: pdf_templates
-- Profile: admin
-- ============================================================================

-- 1. Register Module 60 in t1_core_module_records
INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `has_tree`, `default_view`, `tier`, `is_panel_managed`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `created_by`, `owner`)
VALUES
(60, 'crud', 'pdf_templates', 'PDF Templates', '/pdf-templates',
 '/api/v1/engine/pdf_templates/list', 'bi bi-file-earmark-pdf', '0.0.1', 1, 1, 0, 1, 'tree', 'panel', 1,
 'Modern PDF template designer and document generation engine',
 't1_mod_pdf_template_records', 'ptpl', 'id', '[]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `route_url` = VALUES(`route_url`),
    `api_endpoint` = VALUES(`api_endpoint`),
    `icon_class` = VALUES(`icon_class`),
    `has_grid` = VALUES(`has_grid`),
    `has_tree` = VALUES(`has_tree`),
    `default_view` = VALUES(`default_view`),
    `tier` = VALUES(`tier`),
    `is_panel_managed` = VALUES(`is_panel_managed`),
    `description` = VALUES(`description`);

-- 2. Register Form Sections for Module 60
INSERT INTO `t1_core_section_records`
(`module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(60, 'basic',      'Basic Information',            'bi bi-info-circle',  10, 1, 1, 1, 1, 1),
(60, 'page_setup', 'Page Layout & Format', 'bi bi-file-earmark', 20, 0, 1, 1, 1, 1),
(60, 'content',    'Content & Editor',    'bi bi-grid-1x2',     30, 0, 1, 1, 1, 1),
(60, 'system',     'System',             'bi bi-gear',         40, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `icon_class` = VALUES(`icon_class`);

-- 2.1. Register Picklists for Module 60
INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_system`, `is_active`, `created_by`, `owner`)
VALUES
(140, 60, 'template_scope', 'Template Scope', 'Template scope selector: single record or list aggregation', 1, 1, 1, 1),
(141, 60, 'pdf_page_format', 'PDF Page Format', 'PDF print sheet format', 1, 1, 1, 1),
(142, 60, 'pdf_page_orientation', 'Page Orientation PDF', 'PDF sheet orientation', 1, 1, 1, 1),
(143, 60, 'pdf_template_status', 'PDF Template Status', 'PDF template publication status', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

-- 2.2. Picklist Values for Module 60
INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `is_default`, `is_active`,
 `created_by`, `owner`)
VALUES
(700, 140, 'record', 'Record', 10, 'primary', 'bi bi-file-earmark-text', 1, 1, 1, 1),
(702, 140, 'record_only', 'Record Only', 15, 'teal', 'bi bi-person-badge', 0, 1, 1, 1),
(701, 140, 'list', 'Aggregation / List', 20, 'info', 'bi bi-table', 0, 1, 1, 1),
(710, 141, 'A4', 'A4', 10, 'secondary', 'bi bi-file-earmark', 1, 1, 1, 1),
(711, 141, 'A3', 'A3', 20, 'secondary', 'bi bi-file-earmark', 0, 1, 1, 1),
(712, 141, 'A5', 'A5', 30, 'secondary', 'bi bi-file-earmark', 0, 1, 1, 1),
(713, 141, 'Letter', 'Letter', 40, 'secondary', 'bi bi-file-earmark', 0, 1, 1, 1),
(720, 142, 'portrait', 'Portrait', 10, 'primary', 'bi bi-file-earmark', 1, 1, 1, 1),
(721, 142, 'landscape', 'Landscape', 20, 'info', 'bi bi-file-earmark-text', 0, 1, 1, 1),
(730, 143, 'active', 'Active', 10, 'success', 'bi bi-check-circle', 1, 1, 1, 1),
(731, 143, 'inactive', 'Inactive', 20, 'secondary', 'bi bi-dash-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `color` = VALUES(`color`), `icon_class` = VALUES(`icon_class`);

-- 3. Register Module Fields for Module 60
INSERT INTO `t1_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `picklist_id`, `relation_module`, `relation_table`,
 `relation_key`, `relation_label`, `relation_display`, `validation_rules`,
 `filter_options`, `default_value`, `placeholder`, `created_by`, `owner`)
VALUES
(60,'id','ptpl.id','ID',2001,1,1,0,0,1,1,900,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,1,1),
(60,'name','ptpl.name','Name',1001,1,1,1,0,0,0,10,NULL,NULL,NULL,NULL,NULL,NULL,
 '{"is_link":true}',NULL,NULL,'e.g. Service Ticket Card',1,1),
(60,'code','ptpl.code','Label',1001,1,1,1,0,0,0,20,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,'e.g. TICKET_SUMMARY_PDF',1,1),
(60,'target_module','ptpl.target_module','Target Module',7003,1,1,1,0,0,0,30,NULL,
 'system_modules','t1_core_module_records','name','label',NULL,NULL,NULL,'tickets',NULL,1,1),
(60,'template_scope','ptpl.template_scope','Template Scope',6001,1,1,1,0,0,0,35,140,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,'record','Select scope (record / list)',1,1),
(60,'category','ptpl.category','Category',6001,1,1,1,0,0,0,40,190,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,'general',NULL,1,1),
(60,'language_code','ptpl.language_code','Language',6001,1,1,1,0,0,0,50,8,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,'pl',NULL,1,1),
(60,'filename_pattern','ptpl.filename_pattern','Filename Pattern',1001,0,0,1,0,0,0,60,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,'document_{{ record.id }}.pdf','document_{{ record.id }}.pdf',1,1),
(60,'watermark_text','ptpl.watermark_text','Watermark',1001,0,1,0,0,0,0,70,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,'e.g. COPY',1,1),
(60,'description','ptpl.description','Description',1002,0,1,0,0,0,0,80,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,'Template purpose description',1,1),
(60,'page_format','ptpl.page_format','Page Format',6001,1,1,1,0,0,0,110,141,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,'A4','A4',1,1),
(60,'page_orientation','ptpl.page_orientation','Orientation',6001,1,1,1,0,0,0,120,142,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,'portrait','portrait',1,1),
(60,'margin_top','ptpl.margin_top','Top Margin (mm)',2001,0,0,1,0,0,0,130,NULL,NULL,NULL,NULL,NULL,NULL,
 '{"min":0,"max":100,"step":1}',NULL,'15','15',1,1),
(60,'margin_bottom','ptpl.margin_bottom','Bottom Margin (mm)',2001,0,0,1,0,0,0,140,NULL,NULL,NULL,NULL,NULL,NULL,
 '{"min":0,"max":100,"step":1}',NULL,'15','15',1,1),
(60,'margin_left','ptpl.margin_left','Left Margin (mm)',2001,0,0,1,0,0,0,150,NULL,NULL,NULL,NULL,NULL,NULL,
 '{"min":0,"max":100,"step":1}',NULL,'15','15',1,1),
(60,'margin_right','ptpl.margin_right','Right Margin (mm)',2001,0,0,1,0,0,0,160,NULL,NULL,NULL,NULL,NULL,NULL,
 '{"min":0,"max":100,"step":1}',NULL,'15','15',1,1),
(60,'header_html','ptpl.header_html','HTML Header',1002,0,0,0,0,0,0,210,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(60,'footer_html','ptpl.footer_html','HTML Footer',1002,0,0,0,0,0,0,220,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(60,'body_html','ptpl.body_html','Content',1019,0,0,1,0,0,0,230,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(60,'blocks_json','ptpl.blocks_json','Blocks Structure (JSON)',8002,0,0,0,0,0,0,240,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(60,'css_styles','ptpl.css_styles','CSS Styles',8002,0,0,0,0,0,0,250,NULL,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,NULL,NULL,1,1),
(60,'status','ptpl.status','Status',6001,1,1,1,0,0,0,902,143,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,'active',NULL,1,1),
(60,'created_by','ptpl.created_by','Created By',7004,1,1,0,0,1,1,930,NULL,'system_users',
 't1_mod_users_records','id','username',NULL,
 '{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(60,'owner','ptpl.owner','Owner',7004,1,1,0,0,0,0,910,NULL,'system_users',
 't1_mod_users_records','id','username',NULL,
 '{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(60,'co_owners','ptpl.co_owners','Co-owners',7005,0,1,0,0,0,0,920,NULL,'system_users',
 't1_mod_users_records','id','username',NULL,
 '{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(60,'created_at','ptpl.created_at','Created At',4002,1,1,0,0,1,1,940,NULL,NULL,NULL,NULL,NULL,NULL,
 '{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(60,'updated_at','ptpl.updated_at','Updated At',4002,1,1,0,0,1,1,950,NULL,NULL,NULL,NULL,NULL,NULL,
 '{"is_visible_create":false,"is_visible_edit":false}',NULL,NULL,NULL,1,1),
(60,'special_access','ptpl.special_access','Access',6001,1,1,0,0,1,1,960,80,NULL,NULL,NULL,NULL,NULL,
 NULL,NULL,'1',NULL,1,1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `uitype_id` = VALUES(`uitype_id`),
    `sort_order` = VALUES(`sort_order`);

-- 4. Assign Sections for Module 60 Fields
UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 60 AND s.name = 'basic'
SET f.section_id = s.id
WHERE f.module_id = 60 AND f.field_key IN (
    'name', 'code', 'target_module', 'template_scope', 'category', 'language_code',
    'filename_pattern', 'watermark_text', 'description', 'status'
);

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 60 AND s.name = 'page_setup'
SET f.section_id = s.id
WHERE f.module_id = 60 AND f.field_key IN (
    'page_format', 'page_orientation', 'margin_top', 'margin_bottom',
    'margin_left', 'margin_right'
);

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 60 AND s.name = 'content'
SET f.section_id = s.id
WHERE f.module_id = 60 AND f.field_key IN (
    'header_html', 'footer_html', 'body_html', 'blocks_json', 'css_styles'
);

UPDATE `t1_core_field_records` f
JOIN `t1_core_section_records` s ON s.module_id = 60 AND s.name = 'system'
SET f.section_id = s.id
WHERE f.module_id = 60 AND f.field_key IN (
    'id', 'status', 'created_by',
    'owner', 'co_owners', 'created_at', 'updated_at', 'special_access'
);

-- 5. Register Default Filters for Module 60
INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `created_by`, `owner`)
VALUES
(60, 'all', 'All Templates', 'bi bi-file-earmark-pdf',
 '["name","code","target_module","category","page_format","language_code","status","special_access"]',
 'name', 'ASC', 15, 1, 1, 'public', NULL, 1, 1),
(60, 'active', 'Active Templates', 'bi bi-check-circle',
 '["name","code","target_module","category","page_format","language_code","status","special_access"]',
 'name', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"equals","value":"active"}]', 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions` = VALUES(`conditions`);

-- 6. Insert Demo PDF Templates
INSERT INTO `t2_mod_pdf_template_records`
(`id`, `code`, `name`, `target_module`, `category`, `template_scope`, `page_format`, `page_orientation`,
 `margin_top`, `margin_bottom`, `margin_left`, `margin_right`,
 `header_html`, `footer_html`, `body_html`, `blocks_json`, `css_styles`,
 `filename_pattern`, `watermark_text`, `language_code`, `description`,
 `status`, `special_access`, `created_by`, `owner`)
VALUES
(1, 'TICKET_SUMMARY_PDF', 'Service Ticket Card', 'tickets', 'service', 'record', 'A4', 'portrait',
 12, 12, 12, 12,
 '<div class="pdf-header"><div class="pdf-header-title">SERVICE TICKET SUMMARY</div></div>',
 '<div class="pdf-footer"><span>Ammonly ServiceDesk</span><span>Page {PAGENO} of {nbpg}</span></div>',
 '<div class="pdf-doc-container"><h2>Ticket: {{ record.subject }}</h2></div>',
 JSON_OBJECT('version', '1.0', 'blocks', JSON_ARRAY()),
 '.pdf-doc-container { font-family: sans-serif; font-size: 11pt; color: #1e293b; }',
 'Ticket_{{ record.prefix_number|default(record.id) }}.pdf', NULL, 'pl',
 'Official service ticket summary card with work time logs.', 'active', 1, 1, 1),
(2, 'COMPANY_DOSSIER_PDF', 'Customer Dossier Card', 'companies', 'workspace', 'record', 'A4', 'portrait',
 15, 15, 15, 15,
 '<div class="pdf-header"><div class="pdf-header-title">DOSSIER KONTRAHENTA</div></div>',
 '<div class="pdf-footer"><span>Confidential</span><span>Page {PAGENO} of {nbpg}</span></div>',
 '<div class="pdf-doc-container"><h2>{{ record.company_name }}</h2></div>',
 JSON_OBJECT('version', '1.0', 'blocks', JSON_ARRAY()),
 '.pdf-doc-container { font-family: sans-serif; font-size: 11pt; color: #1e293b; }',
 'Company_{{ record.company_name|default(record.id) }}.pdf', NULL, 'pl',
 'Account and contact details summary.', 'active', 1, 1, 1),
(3, 'PROJECT_BRIEF_PDF', 'Project Summary Brief', 'projects', 'pmo', 'record', 'A4', 'portrait',
 15, 15, 15, 15,
 '<div class="pdf-header"><div class="pdf-header-title">PROJECT REPORT</div></div>',
 '<div class="pdf-footer"><span>Ammonly PMO</span><span>Page {PAGENO} of {nbpg}</span></div>',
 '<div class="pdf-doc-container"><h2>Project: {{ record.name }}</h2></div>',
 JSON_OBJECT('version', '1.0', 'blocks', JSON_ARRAY()),
 '.pdf-doc-container { font-family: sans-serif; font-size: 11pt; color: #1e293b; }',
 'Project_{{ record.name|default(record.id) }}.pdf', NULL, 'pl',
 'Summary report of project milestones, stages, and budget.', 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);
