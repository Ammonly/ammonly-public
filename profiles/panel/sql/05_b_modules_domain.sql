-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_module_records`
(`id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`, `api_endpoint`,
 `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `description`, `table_name`,
 `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`)
VALUES
(84,'crud','calendar',2,'workspace','workspace.calendar',0,'Calendar','/calendar',
 '/api/v1/engine/calendar/list','bi bi-calendar3','1.0.0',1,1,0,'calendar',
 'Meeting and calendar event management module','t2_mod_calendar_records','cal','id','[]',1,1),
(85,'crud','comments',2,'workspace','workspace.comments',0,'Comments','/comments',
 '/api/v1/engine/comments/list','bi bi-chat-left-text','0.0.1',1,1,1,'list',
 'Threaded comments and discussion notes module','t2_mod_comments_records','cmm','id','[]',1,1),
(86,'crud','opportunities',2,'workspace','workspace.opportunities',0,'Opportunities','/opportunities',
 '/api/v1/engine/opportunities/list','bi bi-briefcase','0.0.1',1,1,1,'list',
 'Sales pipeline and commercial opportunities','t2_mod_opportunities_records','opp','id','[]',1,1),
(87,'dynamic','currencies',1,'panel','panel.currencies',1,'Currencies','/settings/currencies',
 '/api/v1/currencies','bi bi-currency-exchange','1.0.0',1,1,1,'list',
 'Currencies and exchange rates catalog','t1_mod_currencies_records','curr','id','[1]',1,1),
(88,'dynamic','taxes',1,'panel','panel.taxes',1,'Taxes & VAT','/settings/taxes',
 '/htmx/tax/tab-rates','bi bi-receipt-cutoff','1.0.0',1,0,0,'list',
 'Tax rates, multi-tax groups, and VAT rules','t1_mod_tax_rates_records','tx','id','[1]',1,1),
(89,'dynamic','discounts',1,'panel','panel.discounts',1,'Discounts & Offers','/settings/discounts',
 '/htmx/discount/list','bi bi-percent','1.0.0',1,1,1,'list',
 'Discount rates and deduction rules catalog','t1_mod_discounts_records','disc','id','[1]',1,1),
(90,'crud','products',2,'workspace','workspace.products',0,'Products','/products',
 '/api/v1/engine/products/list','bi bi-box-seam','0.0.1',1,1,1,'list',
 'Products and physical goods inventory module','t2_mod_products_records','prd','id','[]',1,1),
(91,'crud','services',2,'workspace','workspace.services',0,'Services','/services',
 '/api/v1/engine/services/list','bi bi-tools','0.0.1',1,1,1,'list',
 'Services catalog and consulting packages module','t2_mod_services_records','srv','id','[]',1,1),
(92,'crud','sold_items',2,'workspace','workspace.sold_items',0,'Sold Items','/sold-items',
 '/api/v1/engine/sold_items/list','bi bi-box-arrow-up-right','1.0.0',1,1,1,'list',
 'Unified sold products, services, and digital entitlements registry module',
 't2_mod_sold_items_records','sitm','id','[]',1,1),
(99,'crud','digitals',2,'workspace','workspace.digitals',0,'Digitals','/digitals',
 '/api/v1/engine/digitals/list','bi bi-cloud-check','1.0.0',1,1,1,'list',
 'Digital goods, SaaS subscriptions, software licenses, and virtual entitlements catalog',
 't2_mod_digitals_records','dig','id','[]',1,1),
(102,'crud','inquiries',2,'workspace','workspace.inquiries',0,'Inquiries','/inquiries',
 '/api/v1/engine/inquiries/list','bi bi-chat-square-text','1.0.0',1,1,1,'list',
 'Storefront product/service customer inquiries and Q&A thread management',
 't2_mod_inquiries_records','inq','id','[]',1,1),
(103,'crud','carts',2,'workspace','workspace.carts',0,'Carts','/carts',
 '/api/v1/engine/carts/list','bi bi-cart3','1.0.0',1,1,1,'list',
 'Storefront shopping carts with inventory line items and quote/order conversion',
 't2_mod_carts_records','crt','id','[]',1,1),
(104,'crud','reviews',2,'workspace','workspace.reviews',0,'Product Reviews','/reviews',
 '/api/v1/engine/reviews/list','bi bi-star-half','1.0.0',1,1,1,'list',
 'Storefront customer product reviews, star ratings, moderation, and seller replies',
 't2_mod_reviews_records','crev','id','[]',1,1),
(145,'crud','forms',2,'workspace','workspace.forms',0,'Forms','/forms',
 '/api/v1/engine/forms/list','bi bi-ui-checks-grid','1.0.0',1,1,1,'list',
 'Unified immutable form submission, GDPR consent wording, campaign, and DOI event ledger',
 't2_mod_form_submissions_records','fsub','id','[]',1,1),
(105,'crud','campaigns',2,'workspace','workspace.campaigns',0,'Campaigns','/campaigns',
 '/api/v1/engine/campaigns/list','bi bi-megaphone','1.0.0',1,1,1,'list',
 'Multi-channel marketing campaigns, budgets, goals, and audience participation module',
 't2_mod_campaigns_records','cmpg','id','[]',1,1),
(94,'crud','categories',1,'panel','panel.categories',1,'Categories','/categories',
 '/api/v1/engine/categories/list','bi bi-diagram-3','1.0.0',1,1,1,'list',
 'Product and service category hierarchy','t1_mod_categories_records','cat','id','[1]',1,1),
(97,'crud','users',1,'panel','panel.users',1,'Users',
 '/users','/api/v1/engine/users/list','bi bi-shield-lock','0.0.1',1,1,1,'list',
 'Panel administrator accounts management','t1_mod_users_records','admu','id','[1]',1,1),
(125,'crud','users',3,'cms','cms.users',1,'Users',
 '/users','/api/v1/engine/users/list','bi bi-shop','1.0.0',1,1,1,'list',
 'Registered B2B and B2C customers in the online store','t3_mod_users_records','susr','id','[1,3]',1,1),
(129,'crud','cms_inquiries',3,'cms','cms.inquiries',0,'Product Inquiries','/cms/account/inquiries',
 '/api/v1/engine/cms_inquiries/list','bi bi-chat-square-text','1.1.0',1,0,0,'list',
 'Storefront customer product inquiries and Q&A threads','t3_mod_product_chats_records','sinq','id','[1,3]',1,1),
(230,'crud','system_access',1,'panel','panel.access',1,'Access Rules','/system/access',
 '/api/v1/engine/system_access/list','bi bi-shield-lock-fill','1.0.0',1,1,0,'tree',
 'Role-based and permission matrix access control','t1_mod_access_records','acc','id','[1]',1,1),
(245,'dynamic','system_sharing',1,'panel','panel.sharing',1,'Sharing','/system/sharing',
 '/api/v1/security/sharing-policies','bi bi-share-fill','1.0.0',1,0,0,'tree',
 'Per-tier, per-module governance of Owner, Co-owners, and Shared With fields',
 't1_core_sharing_field_policies','shpol','id','[1]',1,1),
(250,'dynamic','impersonation',1,'panel','panel.impersonation',1,'Impersonation',
 '/system/impersonation','/api/v1/system/impersonation','bi bi-arrow-left-right','1.0.0',1,1,0,'list',
 'User impersonation and session proxy management','t1_mod_user_impersonation_grants','imp','id','[1]',1,1),
(270,'crud','account_lockouts',1,'panel','panel.lockouts',1,'Account Lockouts',
 '/security/lockouts','/api/v1/engine/account_lockouts/list','bi bi-shield-slash','1.0.0',1,1,1,'list',
 'User account security lockout registry and incident monitoring','t1_sys_account_lockouts','lck','id','[1]',1,1),
(285,'crud','sso_providers',1,'panel','panel.sso_providers',1,'SSO Providers',
 '/security/sso-providers','/api/v1/engine/sso_providers/list','bi bi-person-check','1.0.0',1,1,0,'list',
 'SAML 2.0 and OpenID Connect federated identity providers manager','t1_mod_sso_providers','ssop','id','[1]',1,1),
(295,'crud','system_api',1,'panel','panel.system_api',1,'API Accounts','/system/api',
 '/api/v1/panel/system/engine/system_api','bi bi-key-fill','1.0.0',1,1,0,'tree',
 'Multi-tier API accounts, identity bindings, and endpoint inspector','t1_core_api_key_records','apik','id','[1]',1,1),
(335,'crud','server_instances',1,'panel','panel.server_instances',1,'Tenant Instances',
 '/server/instances','/api/v1/admin/server/instances','bi bi-hdd-network','1.0.0',1,1,0,'list',
 'Provisioned SaaS tenant instances catalog','t1_core_tiers','tier','id','[1]',1,1),
(1019,'crud','data_mapping',1,'panel','panel.data_mapping',1,'Data Mapping',
 '/settings/data-mapping','/api/v1/engine/data_mapping/list','bi bi-bezier2','1.0.0',1,1,1,'list',
 'Field and data mapping transformation engine','t1_core_data_mapping_records','dm','id','[1]',1,1),
(1246,'crud','server_dns',1,'panel','panel.server_dns',1,'DNS Servers',
 '/server/dns','/api/v1/engine/server_dns/list','bi bi-globe2','1.0.0',1,1,1,'list',
 'Domain Name System name resolution servers catalog','t1_mod_server_dns_records','dns','id','[1]',1,1),
(1050,'crud','notifications',1,'panel','panel.notifications',1,'Notifications',
 '/system/notifications','/api/v1/engine/notifications/list','bi bi-bell','2.0.0',1,1,1,'list',
 'Scheduled notifications, promo banners, and system alerts across all tiers',
 't1_mod_notifications_records','ntf','id','[1,2,3]',1,1),
(1061,'crud','sync_profiles',1,'panel','panel.sync_profiles',1,'Sync Profiles',
 '/sync/profiles','/api/v1/engine/sync_profiles/list','bi bi-sliders','1.0.0',0,1,0,'list',
 'Legacy Sync Profiles (Replaced by Workflow Engine)','t1_mod_sync_profiles_records','sync','id','[1]',1,1),
(1062,'log','sync_monitor',1,'panel','panel.sync_monitor',1,'Sync Logs',
 '/logs/sync','/api/v1/engine/sync_monitor/list','bi bi-arrow-repeat','1.0.0',1,1,0,'list',
 'REST API Sync Audit Logs','t1_mod_sync_monitor_records','mon','id','[1]',1,1),
(1220,'dynamic','about_libraries',1,'panel','panel.libraries',0,'Libraries','/about/libraries',
 '/api/v1/about/libraries','bi bi-collection','1.0.0',1,1,0,'list',
 'Software library dependencies catalog',NULL,NULL,'id','[1]',1,1),
(1221,'dynamic','about_requirements',1,'panel','panel.requirements',0,'System Requirements','/about/requirements',
 '/api/v1/about/requirements','bi bi-cpu','1.0.0',1,0,0,'dashboard',
 'System environment requirements and security diagnostics',NULL,NULL,'id','[1]',1,1),
(128,'crud','cms_pages',1,'panel','panel.cms_pages',1,'Pages','/cms-pages','/api/v1/engine/cms_pages/list',
 'bi bi-file-earmark-richtext','1.0.0',1,1,1,'list','Static pages and CMS articles management',
 't1_mod_pages_records','spg','id','[1]',1,1),
(135,'crud','cms_shipping_methods',1,'panel','panel.cms_shipping_methods',1,'Shipping Methods',
 '/settings/shipping-methods','/api/v1/engine/cms_shipping_methods/list','bi bi-truck','1.0.0',1,1,1,'list',
 'Storefront shipping methods and carrier rates','t1_mod_shipping_methods_records','sshp','id','[1,3]',1,1),
(136,'crud','cms_payment_methods',1,'panel','panel.cms_payment_methods',1,'Payment Methods',
 '/settings/payment-methods',
 '/api/v1/engine/cms_payment_methods/list','bi bi-credit-card-2-front','1.0.0',1,1,1,'list',
 'Storefront payment methods, fees, and IBAN accounts','t1_mod_payment_methods_records','spay','id','[1,3]',1,1),
(1080,'crud','view_templates',1,'panel','panel.view_templates',1,'Templates','/system/view-templates',
 '/api/v1/engine/view_templates/list','bi bi-layout-text-window-reverse','2.0.0',1,1,1,'list',
 'Universal per-tier shell and view templates with layout slot positions and package importer',
 't1_core_view_template_records','vt','id','[1]',1,1),
(1081,'crud','layout_widgets',1,'panel','panel.layout_widgets',1,'Template Plugins','/system/widgets-layout',
 '/api/v1/engine/layout_widgets/list','bi bi-plug','2.0.0',1,1,1,'list',
 'Unified UI plugins and layout widgets assigned to template positions across tiers',
 't1_core_layout_widgets','lwdg','id','[1]',1,1),
(115,'dynamic','system_debugging',1,'panel','panel.debugging',1,'Debugging & Logs','/system/debugging',
 '/api/v1/debugging/tiers','bi bi-bug','1.0.0',1,0,0,'dashboard',
 'System-wide debugging verbosity management and tier log viewer',NULL,NULL,'id','[1]',1,1),
(116,'dynamic','system_updates',1,'panel','panel.updates',0,'Updates','/system/updates',
 '/api/v1/system/updates','bi bi-cloud-arrow-up','0.0.1',1,0,0,'dashboard',
 'Manual ZIP package updater, per-tier installation serial numbers, and release history',NULL,NULL,'id','[1]',1,1),
(108,'crud','checklist',1,'panel','panel.checklist',1,'Checklist','/automation/checklist',
 '/api/v1/engine/checklist/list','bi bi-list-check','1.0.0',1,1,0,'tree',
 'Universal stage-based checklist and process supervision engine','t1_mod_checklist_records','chk','id','[1]',1,1),
(1083,'crud','system_record_views',1,'panel','panel.record_views',1,'Record Views','/system/record-views',
 '/api/v1/engine/system_record_views/list','bi bi-columns-gap','1.0.0',1,1,0,'list',
 'Declarative workspace views for single-record detail pages','t1_core_record_view_records','rvw','id','[1]',1,1),
(109,'crud','process_targets',2,'workspace','workspace.process_targets',0,'Process Targets','/process-targets',
 '/api/v1/engine/process_targets/list','bi bi-flag-fill','1.0.0',1,1,1,'list',
 'Declarative quotas and KPI targets for process modules','t2_mod_process_targets_records','ptg','id','[]',1,1),
(70,'crud','invoices',2,'workspace','workspace.invoices',0,'Invoices','/invoices',
 '/api/v1/engine/invoices/list','bi bi-receipt-cutoff','1.0.0',1,1,1,'list',
 'Sales e-invoices (FA(3)), named consumer invoices, advances, corrections, and visualizations',
 't2_mod_invoices_records','inv','id','[]',1,1),
(72,'crud','cost_invoices',2,'workspace','workspace.cost_invoices',0,'Purchase Invoices','/cost-invoices',
 '/api/v1/engine/cost_invoices/list','bi bi-file-earmark-arrow-down','1.0.0',1,1,1,'list',
 'Inbound purchase and cost e-invoices (KSeF Subject2/Subject3, QR & manual) registry',
 't2_mod_cost_invoices_records','cinv','id','[]',1,1),
(73,'crud','proforma_invoices',2,'workspace','workspace.proforma_invoices',0,'Proforma Invoices','/proforma-invoices',
 '/api/v1/engine/proforma_invoices/list','bi bi-file-earmark-ruled','1.0.0',1,1,1,'list',
 'Commercial pre-payment proforma documents convertible into statutory ZAL or VAT invoices',
 't2_mod_proforma_invoices_records','pro','id','[]',1,1),
(74,'crud','invoice_payments',2,'workspace','workspace.invoice_payments',0,'Payments & Settlements','/invoice-payments',
 '/api/v1/engine/invoice_payments/list','bi bi-cash-coin','1.0.0',1,1,1,'list',
 'Incoming, outgoing, and refund payment settlements linked M:M to invoices, proformas, and orders',
 't2_mod_invoice_payments_records','ipay','id','[]',1,1),
(110,'crud','bank_accounts',2,'workspace','workspace.bank_accounts',0,'Bank Accounts','/bank-accounts',
 '/api/v1/engine/bank_accounts/list','bi bi-bank2','1.0.0',1,1,1,'list',
 'Organizational, factor, customer, and supplier bank accounts (FA(3) TRachunekBankowy & White List)',
 't2_mod_bank_accounts_records','bnk','id','[]',1,1),
(141,'crud','cms_invoices',3,'cms','cms.cms_invoices',0,'Invoices','/cms/account/invoices',
 '/api/v1/engine/cms_invoices/list','bi bi-receipt-cutoff','1.0.0',0,1,1,'list',
 'Storefront customer account invoices (disabled by default)',
 't3_mod_invoices_records','sinv','id','[]',1,1),
(142,'crud','cms_tickets',3,'cms','cms.cms_tickets',0,'Support Tickets','/cms/account/tickets',
 '/api/v1/cms/account/tickets','bi bi-life-preserver','1.0.0',1,0,0,'list',
 'Unified storefront customer support tickets, returns, and RMA claims',
 't3_mod_tickets_records','stck','id','[]',1,1),
(1063,'log','ksef_sync_logs',1,'panel','panel.ksef_sync_logs',1,'KSeF Logs','/logs/ksef',
 '/api/v1/engine/ksef_sync_logs/list','bi bi-cloud-check','1.0.0',1,1,0,'list',
 'KSeF 2.0 session, encryption, UPO, and synchronization progress audit log',
 't1_logs_ksef_sync_records','klog','id','[1,2,3]',1,1),
(143,'log','logs_ai_chat',1,'panel','panel.logs_ai_chat',1,'AI Chat Logs','/logs/ai-chat',
 '/api/v1/engine/logs_ai_chat/list','bi bi-stars','1.0.0',1,1,1,'list',
 'Immutable chronological audit log of AI Copilot prompts, responses, and proposals',
 't1_logs_ai_chat_records','laic','id','[1]',1,1),
(150,'crud','warehouses',2,'workspace','workspace.warehouses',0,'Warehouses','/warehouses',
 '/api/v1/engine/warehouses/list','bi bi-boxes','1.0.0',1,1,1,'list',
 'Hierarchical physical, digital, and service-capacity warehouses registry',
 't2_mod_warehouses_records','wh','id','[]',1,1),
(151,'crud','goods_receipts',2,'workspace','workspace.goods_receipts',0,'Goods Receipts','/logistics/pz',
 '/api/v1/engine/goods_receipts/list','bi bi-box-arrow-in-down','1.0.0',1,1,1,'list',
 'External warehouse goods receipt documents (PZ) increasing warehouse stock',
 't2_mod_goods_receipts_records','wpz','id','[]',1,1),
(152,'crud','goods_issues',2,'workspace','workspace.goods_issues',0,'Goods Issues','/logistics/wz',
 '/api/v1/engine/goods_issues/list','bi bi-box-arrow-up','1.0.0',1,1,1,'list',
 'External warehouse goods issue documents (WZ) decreasing warehouse stock',
 't2_mod_goods_issues_records','wwz','id','[]',1,1),
(153,'crud','internal_receipts',2,'workspace','workspace.internal_receipts',0,'Internal Receipts',
 '/logistics/pw','/api/v1/engine/internal_receipts/list','bi bi-box-arrow-in-right','1.0.0',1,1,1,'list',
 'Internal warehouse receipt documents (PW) increasing warehouse stock',
 't2_mod_internal_receipts_records','wpw','id','[]',1,1),
(154,'crud','internal_issues',2,'workspace','workspace.internal_issues',0,'Internal Issues','/logistics/rw',
 '/api/v1/engine/internal_issues/list','bi bi-box-arrow-left','1.0.0',1,1,1,'list',
 'Internal warehouse issue documents (RW) decreasing warehouse stock',
 't2_mod_internal_issues_records','wrw','id','[]',1,1),
(155,'crud','warehouse_returns',2,'workspace','workspace.warehouse_returns',0,'Warehouse Returns','/logistics/zw',
 '/api/v1/engine/warehouse_returns/list','bi bi-arrow-return-left','1.0.0',1,1,1,'list',
 'Warehouse return documents (ZW) returning items back into warehouse stock',
 't2_mod_warehouse_returns_records','wzw','id','[]',1,1),
(156,'crud','warehouse_transfers_out',2,'workspace','workspace.warehouse_transfers_out',0,'Transfer Issues',
 '/logistics/mw','/api/v1/engine/warehouse_transfers_out/list','bi bi-arrow-up-right-square','1.0.0',1,1,1,'list',
 'Inter-warehouse transfer issue documents (MW) deducting stock from issuing warehouse',
 't2_mod_warehouse_transfers_out_records','wmw','id','[]',1,1),
(157,'crud','warehouse_transfers_in',2,'workspace','workspace.warehouse_transfers_in',0,'Transfer Receipts',
 '/logistics/mp','/api/v1/engine/warehouse_transfers_in/list','bi bi-arrow-down-left-square','1.0.0',1,1,1,'list',
 'Inter-warehouse transfer receipt documents (MP) adding stock to receiving warehouse',
 't2_mod_warehouse_transfers_in_records','wmp','id','[]',1,1),
(158,'crud','purchase_orders',2,'workspace','workspace.purchase_orders',0,'Purchase Orders',
 '/logistics/purchase-orders','/api/v1/engine/purchase_orders/list','bi bi-bag-plus','1.0.0',1,1,1,'list',
 'Supplier purchase orders targeting a delivery warehouse with commercial line items',
 't2_mod_purchase_orders_records','wpo','id','[]',1,1)
ON DUPLICATE KEY UPDATE
 `type` = VALUES(`type`), `label` = VALUES(`label`), `route_url` = VALUES(`route_url`),
 `api_endpoint` = VALUES(`api_endpoint`), `icon_class` = VALUES(`icon_class`),
 `has_list` = VALUES(`has_list`), `has_grid` = VALUES(`has_grid`), `default_view` = VALUES(`default_view`),
 `tier_id` = VALUES(`tier_id`), `tier` = VALUES(`tier`), `system_key` = VALUES(`system_key`),
 `is_panel_managed` = VALUES(`is_panel_managed`), `table_name` = VALUES(`table_name`),
 `allowed_hosts` = VALUES(`allowed_hosts`), `name` = VALUES(`name`);

UPDATE `t1_core_module_records` SET `has_grid` = 0, `has_tree` = 1, `default_view` = 'tree'
WHERE `name` IN (
    'system_modules', 'system_menu', 'automation_cron', 'settings_parameters', 'system_languages',
    'system_picklists', 'mail_templates', 'system_tags', 'pdf_templates', 'checklist',
    'system_structure', 'system_access', 'system_sharing'
);
UPDATE `t1_core_module_records` SET `has_grid` = 1, `has_tree` = 1, `default_view` = 'tree'
WHERE `name` IN ('system_profiles', 'system_api');
UPDATE `t1_core_module_records` SET `has_list` = 1, `has_grid` = 1, `has_tree` = 0, `default_view` = 'list'
WHERE `name` IN ('workflows', 'sync_profiles', 'view_templates');
UPDATE `t1_core_module_records` SET `has_tree` = 1
WHERE `name` IN ('categories', 'cms_categories', 'warehouses');
UPDATE `t1_core_module_records` SET `has_calendar` = 1, `default_view` = 'calendar'
WHERE `name` = 'calendar' OR (`name` = 'work_time' AND `tier_id` = 2);
UPDATE `t1_core_module_records`
SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'invoice_status',
    `description` = 'Sales e-invoices (FA(3)), named consumer invoices, advances, corrections, and visualizations',
    `assets_json` = CONCAT(
        '{"supports_ksef_sync":true,"supports_ksef_qr_scan":true,"ksef_inbound_sync":false,',
        '"grid_scripts":["/assets/engine/ksef/ksef-modals.js"],',
        '"detail_scripts":["/assets/engine/ksef/ksef-modals.js"]}'
    )
WHERE `id` = 70;

UPDATE `t1_core_module_records`
SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'invoice_status',
    `description` = 'Inbound purchase and cost e-invoices (KSeF Subject2/Subject3, QR & manual) registry',
    `assets_json` = CONCAT(
        '{"supports_ksef_sync":true,"supports_ksef_qr_scan":true,"ksef_inbound_sync":true,',
        '"grid_scripts":["/assets/engine/ksef/ksef-modals.js"],',
        '"detail_scripts":["/assets/engine/ksef/ksef-modals.js",',
        '"/assets/engine/accounting/cost-invoice-order-allocation.js"]}'
    )
WHERE `id` = 72;
UPDATE `t1_core_module_records` SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'proforma_status'
WHERE `id` = 73;
UPDATE `t1_core_module_records`
SET `assets_json` = '{"detail_scripts":["/assets/engine/accounting/payment-line-settlement.js"]}'
WHERE `id` = 74;
UPDATE `t1_core_module_records`
SET `assets_json` = CONCAT(
    '{"supports_purchase_order_reorder":true,',
    '"grid_scripts":["/assets/engine/logistics/catalog-reorder-modal.js"]}'
)
WHERE `id` IN (90, 91, 99);
DELETE FROM `t1_core_module_records` WHERE `id` = 71 AND `name` = 'ksef_sync_logs';
-- Panel Managed Multi-Tier Classification
UPDATE `t1_core_module_records` SET `is_panel_managed` = 1 WHERE `name` IN (
    'system_modules', 'system_menu', 'automation_cron', 'settings_parameters', 'system_fields',
    'system_filters', 'system_languages', 'system_picklists', 'system_tags', 'system_uitypes', 'automation_queue',
    'mail_smtp', 'mail_templates', 'mail_queue', 'system_relations_1m', 'system_relations_mm', 'system_widgets',
    'system_relations_grid', 'system_prefixes', 'system_sections',
    'system_actions', 'mail_servers', 'user_mailboxes', 'mail_reputation', 'mail_reputation_events',
    'pdf_templates', 'workflows', 'checklist', 'integrations',
    'system_structure', 'system_profiles', 'currencies', 'taxes', 'discounts', 'system_access',
    'impersonation', 'account_lockouts', 'user_password_resets', 'data_mapping', 'notifications', 'users',
    'categories', 'cms_pages', 'cms_shipping_methods',
    'cms_payment_methods', 'view_templates', 'layout_widgets',
    'logs_auth', 'logs_sessions', 'logs_cron', 'logs_audit_create', 'logs_audit_read',
    'logs_audit_update', 'logs_audit_delete', 'logs_audit_guest', 'logs_audit_actions', 'logs_api', 'logs_ai_chat',
    'sync_monitor'
) OR `id` = 1063;
UPDATE `t1_core_module_records` SET `is_panel_managed` = 0 WHERE `name` IN (
    'dashboard', 'maps', 'about_licenses', 'about_libraries', 'contacts', 'companies', 'partners', 'tickets',
    'contracts', 'webmail', 'emails', 'quotes', 'orders', 'invoices', 'cost_invoices', 'proforma_invoices',
    'invoice_payments', 'bank_accounts', 'cms_invoices', 'projects',
    'project_stages', 'project_tasks', 'work_time', 'documents', 'calendar', 'comments', 'opportunities',
    'products', 'services', 'digitals', 'sold_items', 'knowledge_base', 'inquiries', 'carts', 'reviews',
    'campaigns', 'newsletter', 'forms', 'cms_categories', 'cms_inquiries', 'cms_tickets', 'process_targets',
    'warehouses', 'goods_receipts', 'goods_issues', 'internal_receipts', 'internal_issues',
    'warehouse_returns', 'warehouse_transfers_out', 'warehouse_transfers_in', 'purchase_orders',
    'server_instances', 'sso_providers', 'sync_profiles',
    'system_api', 'system_debugging', 'system_record_views', 'system_sharing', 'system_updates'
);
UPDATE `t1_core_module_records` SET `has_kanban` = 1, `kanban_field_name` = 'inquiry_status' WHERE `name` = 'inquiries';
UPDATE `t1_core_module_records` SET `has_kanban` = 1, `kanban_field_name` = 'review_status' WHERE `name` = 'reviews';
UPDATE `t1_core_module_records` SET `has_kanban` = 1, `kanban_field_name` = 'campaign_status'
WHERE `name` = 'campaigns';
UPDATE `t1_core_module_records` SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'cart_status'
WHERE `name` = 'carts';
UPDATE `t1_core_module_records` SET `has_nested_set` = 1 WHERE `id` = 150 AND `name` = 'warehouses';
UPDATE `t1_core_module_records` SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'document_status'
WHERE `id` IN (151, 152, 153, 154, 155, 156, 157);
UPDATE `t1_core_module_records` SET `has_line_items` = 1, `has_kanban` = 1, `kanban_field_name` = 'po_status'
WHERE `id` = 158;
UPDATE `t1_core_module_records` SET `has_list` = 0, `has_grid` = 0
WHERE `id` IN (129, 142) OR `name` IN ('cms_inquiries', 'cms_tickets');

UPDATE `t1_core_module_records` SET `has_kanban` = 1, `kanban_field_name` = 'opportunity_status',
    `process_config_json` = CONCAT(
        '{"stage_field":"opportunity_status","pipeline_type_field":"opportunity_type","amount_field":"value",',
        '"currency_field":"currency","cost_field":"estimated_cost","margin_field":"estimated_margin",',
        '"billing_interval_field":"billing_interval","probability_field":"probability",',
        '"probability_mode":"checklist_or_stage","weighted_amount_field":"weighted_value",',
        '"close_date_field":"end_date","stage_entered_at_field":"stage_entered_at",',
        '"transition_reason_field":"status_reason"}'
    )
WHERE `name` = 'opportunities';

UPDATE `t1_core_module_records`
SET `type` = 'dynamic'
WHERE `name` IN ('maps', 'pricing_lookup', 'cms_catalog', 'cms_cart');

UPDATE `t1_core_module_records`
SET `has_list` = 0, `has_grid` = 0
WHERE `name` = 'cms_cart';

UPDATE `t1_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_create":true}')
)
WHERE `name` IN (
    'automation_queue', 'data_mapping', 'server_instances',
    'cms_companies', 'cms_contacts', 'cms_orders', 'cms_inquiries', 'cms_tickets'
);

