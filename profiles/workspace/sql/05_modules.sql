-- For full copyright and license information, please see the LICENSE.md file.

-- file that was distributed with this source code.

INSERT INTO `t2_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `tier_id`, `tier`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `created_by`, `owner`)
VALUES
(35,'dynamic','dashboard',       'Dashboard',     '/dashboard',
 '/api/v1/engine/dashboard/list',          'bi bi-speedometer2',    '0.0.1',1,0,1,'grid', 2, 'workspace',
 'Main system analytics dashboard with configurable Gridstack widgets',NULL,NULL,'id','[2]',1,1),
(36,'dynamic','maps',            'Map',          '/maps',
 '/api/v1/maps',                         'bi bi-geo-alt',         '1.0.0',1,0,0,'list', 2, 'workspace',
 'CRM business GIS map, geocoding and routing module',NULL,NULL,'id','[2]',1,1),
(38,'crud','contacts',           'Contacts',      '/contacts',
 '/api/v1/engine/contacts/list',           'bi bi-person-vcard',    '0.0.1',1,1,1,'list', 2, 'workspace',
 'Contact and person data management module','t2_mod_contacts_records','cnt','id','[]',1,1),
(39,'crud','companies',          'Companies',         '/companies',
 '/api/v1/engine/companies/list',          'bi bi-building',        '0.0.1',1,1,1,'list', 2, 'workspace',
 'Company and customer data management module','t2_mod_companies_records','cmp','id','[]',1,1),
(40,'crud','partners',           'Partners',     '/partners',
 '/api/v1/engine/partners/list',           'bi bi-people',          '0.0.1',1,1,1,'list', 2, 'workspace',
 'Business partners and cooperation management module','t2_mod_partners_records','ptn','id','[]',1,1),
(50,'crud','tickets',           'Tickets',    '/tickets',
 '/api/v1/engine/tickets/list',           'bi bi-ticket-detailed', '0.0.1',1,1,1,'list', 2, 'workspace',
 'Service ticket, incident, and Helpdesk management module',
 't2_mod_tickets_records','tck','id','[]',1,1),
(51,'crud','contracts',         'Contracts',         '/contracts',
 '/api/v1/engine/contracts/list',         'bi bi-file-earmark-check','0.0.1',1,1,1,'list', 2, 'workspace',
 'Service contract, flat-rate package, and SLA management module',
 't2_mod_contracts_records','ctr','id','[]',1,1),
(56,'dynamic','webmail',            'Mail Client', '/mail',
 '/htmx/mail/folders',                  'bi bi-envelope-open',   '1.0.0',1,0,1,'list', 2, 'workspace',
 'Webmail mail client for managing emails',NULL,NULL,'id','[]',1,1),
(57,'crud','user_mailboxes',        'Mailboxes', '/mailboxes',
 '/api/v1/engine/user_mailboxes/list',    'bi bi-inboxes',         '1.0.0',1,1,1,'list', 2, 'workspace',
 'User and team mailboxes configuration',
 't2_mod_user_mailboxes_records','cmbox','id','[]',1,1),
(67,'crud','emails',                'Emails', '/emails',
 '/api/v1/engine/emails/list',            'bi bi-envelope-at',     '1.0.0',1,1,1,'list', 2, 'workspace',
 'CRM email communication and record thread registry',
 't2_mod_emails_records','eml','id','[]',1,1),
(75,'crud','projects',          'Projects',      '/projects',
 '/api/v1/engine/projects/list',          'bi bi-kanban',          '0.0.1',1,1,1,'list', 2, 'workspace',
 'Project management, budget, and schedule tracking module','t2_mod_projects_records','prj','id','[]',1,1),
(76,'crud','project_stages',     'Project Stages',         '/project-stages',
 '/api/v1/engine/project_stages/list',    'bi bi-diagram-3',       '0.0.1',1,1,1,'list', 2, 'workspace',
 'Project stages, milestones, and WBS module','t2_mod_project_stages_records','stg','id','[]',1,1),
(77,'crud','project_tasks',      'Tasks',       '/project-tasks',
 '/api/v1/engine/project_tasks/list',     'bi bi-check2-square',   '0.0.1',1,1,1,'list', 2, 'workspace',
 'Project tasks, dependencies, and resource allocation module','t2_mod_project_tasks_records','tsk','id','[]',1,1),
(78,'crud','work_time',          'Work Time',    '/work-time',
 '/api/v1/engine/work_time/list',         'bi bi-stopwatch',       '0.0.1',1,1,1,'calendar', 2, 'workspace',
 'Work time logging and approval module for projects','t2_mod_work_time_records','wt','id','[]',1,1),
(66,'crud','quotes',               'Quotes',         '/quotes',
 '/api/v1/engine/quotes/list',            'bi bi-receipt',         '0.0.1',1,1,1,'list', 2, 'workspace',
 'Quotes and commercial offers management module','t2_mod_quotes_records','quo','id','[]',1,1),
(69,'crud','orders',               'Orders',         '/orders',
 '/api/v1/engine/orders/list',            'bi bi-bag-check',       '0.0.1',1,1,1,'list', 2, 'workspace',
 'Customer sales orders and delivery tracking module','t2_mod_orders_records','ord','id','[]',1,1),
(85,'crud','comments',             'Comments',       '/comments',
 '/api/v1/engine/comments/list',          'bi bi-chat-left-text',  '0.0.1',1,1,1,'list', 2, 'workspace',
 'Threaded comments and discussion notes module','t2_mod_comments_records','cmm','id','[]',1,1),
(86,'crud','opportunities',        'Opportunities',  '/opportunities',
 '/api/v1/engine/opportunities/list',     'bi bi-briefcase',       '0.0.1',1,1,1,'list', 2, 'workspace',
 'Sales pipeline and commercial opportunities module','t2_mod_opportunities_records','opp','id','[]',1,1),
(90,'crud','products',             'Products',       '/products',
 '/api/v1/engine/products/list',          'bi bi-box-seam',        '0.0.1',1,1,1,'list', 2, 'workspace',
 'Products and physical goods inventory module','t2_mod_products_records','prd','id','[]',1,1),
(91,'crud','services',             'Services',       '/services',
 '/api/v1/engine/services/list',          'bi bi-tools',           '0.0.1',1,1,1,'list', 2, 'workspace',
 'Services catalog and consulting packages module','t2_mod_services_records','srv','id','[]',1,1),
(92,'crud','sold_items',           'Sold Items',     '/sold-items',
 '/api/v1/engine/sold_items/list',        'bi bi-box-arrow-up-right','1.0.0',1,1,1,'list', 2, 'workspace',
 'Unified sold products, services, and digital entitlements registry module',
 't2_mod_sold_items_records','sitm','id','[]',1,1),
(84,'crud','calendar',             'Calendar',       '/calendar',
 '/api/v1/engine/calendar/list',          'bi bi-calendar3',       '1.0.0',1,1,0,'calendar', 2, 'workspace',
 'Meeting, task, and calendar event management module','t2_mod_calendar_records','cal','id','[]',1,1),
(79,'crud','documents',            'Documents',      '/documents',
 '/api/v1/engine/documents/list',         'bi bi-file-earmark-text','1.0.0',1,1,1,'list', 2, 'workspace',
 'Documents, files, notes, and attachment versioning management module','t2_mod_documents_records','doc','id','[]',1,1),
(94,'crud','categories',           'Categories',      '/categories',
 '/api/v1/engine/categories/list',        'bi bi-diagram-3',       '1.0.0',1,1,1,'list', 2, 'workspace',
 'Product and service taxonomy and categories catalog','t2_mod_categories_records','cat','id','[]',1,1),
(145,'crud','forms',               'Forms',           '/forms',
 '/api/v1/engine/forms/list',             'bi bi-ui-checks-grid',  '1.0.0',1,1,1,'list', 2, 'workspace',
 'Unified immutable form submission, GDPR consent wording, campaign, and DOI event ledger',
 't2_mod_form_submissions_records','fsub','id','[]',1,1),
(96,'crud','suppliers',            'Suppliers',       '/suppliers',
 '/api/v1/engine/suppliers/list',         'bi bi-truck',           '1.0.0',1,1,1,'list', 2, 'workspace',
 'IT hardware and service suppliers, manufacturers, and brands catalog','t2_mod_suppliers_records','sup','id','[]',1,1),
(99,'crud','digitals',             'Digitals',        '/digitals',
 '/api/v1/engine/digitals/list',          'bi bi-cloud-check',     '1.0.0',1,1,1,'list', 2, 'workspace',
 'Digital goods, SaaS subscriptions, software licenses, vouchers, and virtual entitlements catalog',
 't2_mod_digitals_records','dig','id','[]',1,1),
(101,'crud','knowledge_base',      'Knowledge Base',  '/knowledge-base',
 '/api/v1/engine/knowledge_base/list',    'bi bi-journal-bookmark','1.0.0',1,1,1,'list', 2, 'workspace',
 'Technical solutions, troubleshooting guides, and FAQ knowledge base',
 't2_mod_knowledge_base_records','kb','id','[]',1,1),
(102,'crud','inquiries',         'Inquiries',       '/inquiries',
 '/api/v1/engine/inquiries/list',         'bi bi-chat-square-text','1.0.0',1,1,1,'list', 2, 'workspace',
 'Storefront product/service customer inquiries and Q&A thread management',
 't2_mod_inquiries_records','inq','id','[]',1,1),
(103,'crud','carts',             'Carts',           '/carts',
 '/api/v1/engine/carts/list',             'bi bi-cart3',           '1.0.0',1,1,1,'list', 2, 'workspace',
 'Storefront shopping carts with document line items and quote/order conversion',
 't2_mod_carts_records','crt','id','[]',1,1),
(104,'crud','reviews',           'Product Reviews', '/reviews',
 '/api/v1/engine/reviews/list',           'bi bi-star-half',       '1.0.0',1,1,1,'list', 2, 'workspace',
 'Storefront customer product reviews, star ratings, moderation, and seller replies',
 't2_mod_reviews_records','crev','id','[]',1,1),
(105,'crud','campaigns',         'Campaigns',       '/campaigns',
 '/api/v1/engine/campaigns/list',         'bi bi-megaphone',       '1.0.0',1,1,1,'list', 2, 'workspace',
 'Multi-channel marketing campaigns, budgets, goals, and audience participation module',
 't2_mod_campaigns_records','cmpg','id','[]',1,1),
(109,'crud','process_targets',   'Process Targets', '/process-targets',
 '/api/v1/engine/process_targets/list',   'bi bi-flag-fill',       '1.0.0',1,1,1,'list', 2, 'workspace',
 'Declarative quotas and KPI targets for any process-enabled module',
 't2_mod_process_targets_records','ptg','id','[]',1,1),
(70,'crud','invoices',           'Invoices',        '/invoices',
 '/api/v1/engine/invoices/list',          'bi bi-receipt-cutoff',  '1.0.0',1,1,1,'list', 2, 'workspace',
 'Sales e-invoices (FA(3)), named consumer invoices, advances, corrections, and visualizations',
 't2_mod_invoices_records','inv','id','[]',1,1),
(72,'crud','cost_invoices',      'Purchase Invoices','/cost-invoices',
 '/api/v1/engine/cost_invoices/list',     'bi bi-file-earmark-arrow-down','1.0.0',1,1,1,'list', 2, 'workspace',
 'Inbound purchase and cost e-invoices (KSeF Subject2/Subject3, QR & manual) registry',
 't2_mod_cost_invoices_records','cinv','id','[]',1,1),
(73,'crud','proforma_invoices',  'Proforma Invoices','/proforma-invoices',
 '/api/v1/engine/proforma_invoices/list', 'bi bi-file-earmark-ruled','1.0.0',1,1,1,'list', 2, 'workspace',
 'Commercial pre-payment proforma documents convertible into statutory ZAL or VAT invoices',
 't2_mod_proforma_invoices_records','pro','id','[]',1,1),
(74,'crud','invoice_payments',   'Payments & Settlements','/invoice-payments',
 '/api/v1/engine/invoice_payments/list',  'bi bi-cash-coin',       '1.0.0',1,1,1,'list', 2, 'workspace',
 'Incoming, outgoing, and refund payment settlements linked M:M to invoices, proformas, and orders',
 't2_mod_invoice_payments_records','ipay','id','[]',1,1),
(110,'crud','bank_accounts',     'Bank Accounts',   '/bank-accounts',
 '/api/v1/engine/bank_accounts/list',     'bi bi-bank2',           '1.0.0',1,1,1,'list', 2, 'workspace',
 'Organizational, factor, customer, and supplier bank accounts (FA(3) TRachunekBankowy & White List)',
 't2_mod_bank_accounts_records','bnk','id','[]',1,1),
(1050,'crud','notifications',    'Notifications',   '/notifications',
 '/api/v1/engine/notifications/list',   'bi bi-bell',            '2.0.0',1,1,1,'list', 2, 'workspace',
 'Scheduled notifications, promo banners, and system alerts',
 't2_mod_notifications_records','ntf','id','[]',1,1),
(6,'log','logs_cron','Cron Logs','/logs/cron',
 '/api/v1/engine/logs_cron/list','bi bi-cpu','1.0.0',1,1,1,'list', 2, 'workspace',
 'Background task runner execution logs','t2_logs_cron_records','lc','id','[1]',1,1),
(7,'crud','automation_cron','CRON','/automation/cron',
 '/api/v1/engine/automation_cron/list','bi bi-clock-history','1.0.0',1,1,0,'tree', 2, 'workspace',
 'Scheduled cron task manager','t2_mod_cron_records','c','id','[1]',1,1),
(20,'crud','automation_queue','Task Queue','/automation/queue',
 '/api/v1/engine/automation_queue/list','bi bi-stack','1.0.0',1,1,1,'list', 2, 'workspace',
 'Background task processing queue monitor','t2_mod_queue_records','q','id','[1]',1,1),
(21,'crud','mail_smtp','SMTP Servers','/mail/smtp',
 '/api/v1/engine/mail_smtp/list','bi bi-server','1.0.0',1,1,1,'list', 2, 'workspace',
 'Outgoing SMTP mail servers configuration','t2_mod_mail_smtp_records','ms','id','[1]',1,1),
(23,'crud','mail_queue','Email Queue','/mail/queue',
 '/api/v1/engine/mail_queue/list','bi bi-envelope-paper','1.0.0',1,1,1,'list', 2, 'workspace',
 'Outgoing email dispatch queue and audit','t2_mod_mail_queue_records','mq','id','[1]',1,1),
(45,'log','logs_api','API Logs','/system/logs-api',
 '/api/v1/engine/logs_api/list','bi bi-activity','1.0.0',1,1,1,'list', 2, 'workspace',
 'REST/HTMX API requests performance registry','t2_logs_api_requests_records','lapi','id','[1]',1,1),
(1062,'log','sync_monitor','Sync Logs','/logs/sync',
 '/api/v1/engine/sync_monitor/list','bi bi-arrow-repeat','1.0.0',1,1,0,'list', 2, 'workspace',
 'REST API Sync Audit Logs','t2_mod_sync_monitor_records','mon','id','[1]',1,1),
(53,'crud','mail_servers','Mail Servers','/mail/servers',
 '/api/v1/engine/mail_servers/list','bi bi-hdd-network','1.0.0',1,1,1,'list', 2, 'workspace',
 'Mail servers and relay connections','t2_mod_mail_servers_records','msrv','id','[1]',1,1),
(55,'log','user_password_resets','Password Reset','/security/password-resets',
 '/api/v1/engine/user_password_resets/list','bi bi-shield-lock','1.0.0',1,1,1,'list', 2, 'workspace',
 'Password reset token audit registry','t2_mod_user_password_resets_records','upr','id','[1]',1,1),
(65,'crud','workflows','Workflows','/automation/workflows',
 '/api/v1/engine/workflows/list','bi bi-diagram-3-fill','1.0.0',1,1,1,'list', 2, 'workspace',
 'Automation workflow and trigger engine','t2_mod_workflows_records','wf','id','[1]',1,1),
(16,'crud','users','Users','/users',
 '/api/v1/engine/users/list','bi bi-people','1.0.0',1,1,1,'list', 2, 'workspace',
 'CRM user accounts management module','t2_mod_users_records','usr','id','[1,2]',1,1),
(270,'crud','account_lockouts','Account Lockouts','/security/lockouts',
 '/api/v1/engine/account_lockouts/list','bi bi-shield-slash','1.1.0',1,1,1,'list', 2, 'workspace',
 'User account security lockout registry and incident monitoring','t2_sys_account_lockouts','lck','id','[1]',1,1),
(150,'crud','warehouses','Warehouses','/warehouses',
 '/api/v1/engine/warehouses/list','bi bi-boxes','1.0.0',1,1,1,'list', 2, 'workspace',
 'Hierarchical physical, digital, and service-capacity warehouses registry',
 't2_mod_warehouses_records','wh','id','[]',1,1),
(151,'crud','goods_receipts','Goods Receipts','/logistics/pz',
 '/api/v1/engine/goods_receipts/list','bi bi-box-arrow-in-down','1.0.0',1,1,1,'list', 2, 'workspace',
 'External warehouse goods receipt documents (PZ) increasing warehouse stock',
 't2_mod_goods_receipts_records','wpz','id','[]',1,1),
(152,'crud','goods_issues','Goods Issues','/logistics/wz',
 '/api/v1/engine/goods_issues/list','bi bi-box-arrow-up','1.0.0',1,1,1,'list', 2, 'workspace',
 'External warehouse goods issue documents (WZ) decreasing warehouse stock',
 't2_mod_goods_issues_records','wwz','id','[]',1,1),
(153,'crud','internal_receipts','Internal Receipts','/logistics/pw',
 '/api/v1/engine/internal_receipts/list','bi bi-box-arrow-in-right','1.0.0',1,1,1,'list', 2, 'workspace',
 'Internal warehouse receipt documents (PW) increasing warehouse stock',
 't2_mod_internal_receipts_records','wpw','id','[]',1,1),
(154,'crud','internal_issues','Internal Issues','/logistics/rw',
 '/api/v1/engine/internal_issues/list','bi bi-box-arrow-left','1.0.0',1,1,1,'list', 2, 'workspace',
 'Internal warehouse issue documents (RW) decreasing warehouse stock',
 't2_mod_internal_issues_records','wrw','id','[]',1,1),
(155,'crud','warehouse_returns','Warehouse Returns','/logistics/zw',
 '/api/v1/engine/warehouse_returns/list','bi bi-arrow-return-left','1.0.0',1,1,1,'list', 2, 'workspace',
 'Warehouse return documents (ZW) returning items back into warehouse stock',
 't2_mod_warehouse_returns_records','wzw','id','[]',1,1),
(156,'crud','warehouse_transfers_out','Transfer Issues','/logistics/mw',
 '/api/v1/engine/warehouse_transfers_out/list','bi bi-arrow-up-right-square','1.0.0',1,1,1,'list', 2, 'workspace',
 'Inter-warehouse transfer issue documents (MW) deducting stock from issuing warehouse',
 't2_mod_warehouse_transfers_out_records','wmw','id','[]',1,1),
(157,'crud','warehouse_transfers_in','Transfer Receipts','/logistics/mp',
 '/api/v1/engine/warehouse_transfers_in/list','bi bi-arrow-down-left-square','1.0.0',1,1,1,'list', 2, 'workspace',
 'Inter-warehouse transfer receipt documents (MP) adding stock to receiving warehouse',
 't2_mod_warehouse_transfers_in_records','wmp','id','[]',1,1),
(158,'crud','purchase_orders','Purchase Orders','/logistics/purchase-orders',
 '/api/v1/engine/purchase_orders/list','bi bi-bag-plus','1.0.0',1,1,1,'list', 2, 'workspace',
 'Supplier purchase orders targeting a delivery warehouse with commercial line items',
 't2_mod_purchase_orders_records','wpo','id','[]',1,1)
ON DUPLICATE KEY UPDATE
 `type` = VALUES(`type`),
 `label` = VALUES(`label`),
 `icon_class` = VALUES(`icon_class`),
 `has_list` = VALUES(`has_list`),
 `has_grid` = VALUES(`has_grid`),
 `default_view` = VALUES(`default_view`),
 `description` = VALUES(`description`),
 `tier_id` = VALUES(`tier_id`),
 `tier` = VALUES(`tier`),
 `table_name` = VALUES(`table_name`),
 `allowed_hosts` = VALUES(`allowed_hosts`),
 `name` = VALUES(`name`);

UPDATE `t2_core_module_records`
SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'invoice_status',
    `description` = 'Sales e-invoices (FA(3)), named consumer invoices, advances, corrections, and visualizations',
    `assets_json` = CONCAT(
        '{"supports_ksef_sync":true,"supports_ksef_qr_scan":true,"ksef_inbound_sync":false,',
        '"grid_scripts":["/assets/engine/ksef/ksef-modals.js"],',
        '"detail_scripts":["/assets/engine/ksef/ksef-modals.js"]}'
    )
WHERE `id` = 70;

UPDATE `t2_core_module_records`
SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'invoice_status',
    `description` = 'Inbound purchase and cost e-invoices (KSeF Subject2/Subject3, QR & manual) registry',
    `assets_json` = CONCAT(
        '{"supports_ksef_sync":true,"supports_ksef_qr_scan":true,"ksef_inbound_sync":true,',
        '"grid_scripts":["/assets/engine/ksef/ksef-modals.js"],',
        '"detail_scripts":["/assets/engine/ksef/ksef-modals.js",',
        '"/assets/engine/accounting/cost-invoice-order-allocation.js"]}'
    )
WHERE `id` = 72;

UPDATE `t2_core_module_records`
SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'proforma_status'
WHERE `id` = 73;

UPDATE `t2_core_module_records`
SET `assets_json` = '{"detail_scripts":["/assets/engine/accounting/payment-line-settlement.js"]}'
WHERE `id` = 74;

UPDATE `t2_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_purchase_order_reorder":true,',
    '"grid_scripts":["/assets/engine/logistics/catalog-reorder-modal.js"]}'
)
WHERE `id` IN (90, 91, 99);

UPDATE `t2_core_module_records`
SET `has_calendar` = 1, `default_view` = 'calendar'
WHERE `name` = 'calendar' OR (`name` = 'work_time' AND `tier_id` = 2);

UPDATE `t2_core_module_records`
SET `has_kanban` = 1, `kanban_field_name` = 'inquiry_status'
WHERE `name` = 'inquiries';

UPDATE `t2_core_module_records`
SET `has_kanban` = 1, `kanban_field_name` = 'review_status'
WHERE `name` = 'reviews';

UPDATE `t2_core_module_records`
SET `has_kanban` = 1, `kanban_field_name` = 'campaign_status'
WHERE `name` = 'campaigns';

UPDATE `t2_core_module_records`
SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'cart_status'
WHERE `name` = 'carts';

UPDATE `t2_core_module_records`
SET `has_tree` = 1, `has_nested_set` = 1
WHERE `id` = 150 AND `name` = 'warehouses';

UPDATE `t2_core_module_records`
SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'document_status'
WHERE `id` IN (151, 152, 153, 154, 155, 156, 157);

UPDATE `t2_core_module_records`
SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'po_status'
WHERE `id` = 158;

UPDATE `t2_core_module_records`
SET `has_kanban` = 1,
    `kanban_field_name` = 'opportunity_status',
    `process_config_json` = CONCAT(
        '{"stage_field":"opportunity_status","pipeline_type_field":"opportunity_type",',
        '"amount_field":"value","currency_field":"currency","cost_field":"estimated_cost",',
        '"margin_field":"estimated_margin","billing_interval_field":"billing_interval",',
        '"probability_field":"probability","probability_mode":"checklist_or_stage",',
        '"weighted_amount_field":"weighted_value","close_date_field":"end_date",',
        '"stage_entered_at_field":"stage_entered_at","transition_reason_field":"status_reason"}'
    )
WHERE `name` = 'opportunities';

UPDATE `t2_core_module_records`
SET `type` = 'dynamic'
WHERE `name` IN ('maps', 'pricing_lookup');

UPDATE `t2_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_create":true}')
)
WHERE `name` IN ('automation_queue', 'dav', 'line_items');

UPDATE `t2_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_edit":true}')
)
WHERE `name` = 'forms';

UPDATE `t2_core_module_records`
SET `is_configuration` = 1, `is_panel_managed` = 1
WHERE `id` IN (6, 7, 16, 20, 21, 23, 45, 53, 55, 65, 270, 1062);

DELETE FROM `t2_core_module_records` WHERE `id` = 71 AND `name` = 'ksef_sync_logs';

UPDATE `t2_core_module_records`
SET `has_grid` = 0, `has_tree` = 1, `default_view` = 'tree'
WHERE `id` = 7 AND `name` = 'automation_cron';

UPDATE `t2_core_module_records`
SET `system_key` = 'crm.reviews'
WHERE `id` = 104 AND `name` = 'reviews' AND (`system_key` IS NULL OR `system_key` = '');

UPDATE `t2_core_module_records`
SET `system_key` = 'crm.campaigns'
WHERE `id` = 105 AND `name` = 'campaigns' AND (`system_key` IS NULL OR `system_key` = '');

UPDATE `t2_core_module_records`
SET `system_key` = CONCAT('crm.', `name`)
WHERE `id` IN (73, 74, 110, 145) AND (`system_key` IS NULL OR `system_key` = '');

UPDATE `t2_core_module_records`
SET `system_key` = CONCAT('workspace.', `name`)
WHERE `id` BETWEEN 150 AND 158 AND (`system_key` IS NULL OR `system_key` = '');
