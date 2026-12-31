-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Profile CMS: Modules Configuration
-- ============================================================================

INSERT INTO `t3_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `tier_id`, `tier`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `created_by`, `owner`)
VALUES
(120, 'crud', 'cms_products', 'CMS Products', '/cms/products',
 '/api/v1/engine/cms_products/list', 'bi bi-box-seam', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Catalog of products available for online sale', 't3_mod_products_records',
 'sprod', 'id', '[]', 1, 1),
(121, 'crud', 'cms_services', 'CMS Services', '/cms/services',
 '/api/v1/engine/cms_services/list', 'bi bi-tools', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Catalog of services available for online sale', 't3_mod_services_records',
 'sserv', 'id', '[]', 1, 1),
(122, 'crud', 'cms_categories', 'Categories', '/cms/categories',
 '/api/v1/engine/cms_categories/list', 'bi bi-diagram-3', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Store taxonomy and category structure', 't3_mod_categories_records',
 'scat', 'id', '[]', 1, 1),
(123, 'crud', 'cms_orders', 'Orders', '/cms/orders',
 '/api/v1/engine/cms_orders/list', 'bi bi-bag-check', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Store order log and fulfillment management', 't3_mod_orders_records',
 'sord', 'id', '[]', 1, 1),
(124, 'dynamic', 'cms_cart', 'Cart', '/cms/cart',
 '/api/v1/engine/cms_cart/list', 'bi bi-cart3', '1.0.0', 1, 0, 0, 'list', 3, 'cms',
 'Active guest and customer shopping cart sessions', 't3_mod_cart_records',
 'scrt', 'id', '[]', 1, 1),
(125, 'crud', 'users', 'Users', '/users',
 '/api/v1/engine/users/list', 'bi bi-people', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Registered B2B and B2C customers in the online store', 't3_mod_users_records',
 'susr', 'id', '[1,3]', 1, 1),
(126, 'crud', 'cms_companies', 'Companies (B2B)', '/cms/companies',
 '/api/v1/engine/cms_companies/list', 'bi bi-building', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'B2B purchasing companies synchronized with Workspace', 't3_mod_companies_records',
 'scmp', 'id', '[]', 1, 1),
(127, 'crud', 'cms_contacts', 'Contacts (B2C)', '/cms/contacts',
 '/api/v1/engine/cms_contacts/list', 'bi bi-person-vcard', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'B2C private customers synchronized with Workspace', 't3_mod_contacts_records',
 'scnt', 'id', '[]', 1, 1),
(129, 'crud', 'cms_inquiries', 'Product Inquiries', '/cms/account/inquiries',
 '/api/v1/engine/cms_inquiries/list', 'bi bi-chat-square-text', '1.1.0', 1, 0, 0, 'list', 3, 'cms',
 'CMS customer product inquiries and conversations', 't3_mod_product_chats_records',
 'sinq', 'id', '[]', 1, 1),
(131, 'dynamic', 'cms_reviews', 'Reviews', '/cms/reviews',
 '/api/v1/cms/reviews', 'bi bi-star', '1.0.0', 1, 0, 0, 'list', 3, 'cms',
 'CMS customer reviews and ratings management', 't3_mod_reviews_records',
 'rev', 'id', '[]', 1, 1),
(132, 'dynamic', 'dashboard', 'Dashboard', '/dashboard',
 '/api/v1/engine/dashboard/list', 'bi bi-speedometer2', '1.0.0', 1, 0, 1, 'grid', 3, 'cms',
 'CMS operations and analytics dashboard', NULL, NULL, 'id', '[1,3]', 1, 1),
(134, 'dynamic', 'cms_checkout', 'CMS Checkout', '/checkout',
 '/api/v1/cms/checkout', 'bi bi-credit-card', '1.0.0', 1, 0, 0, 'list', 3, 'cms',
 'CMS checkout, B2B/B2C order placement and confirmations', 't3_mod_orders_records',
 'ord', 'id', '[]', 1, 1),
(135, 'crud', 'cms_shipping_methods', 'Shipping Methods', '/settings/shipping-methods',
 '/api/v1/engine/cms_shipping_methods/list', 'bi bi-truck', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'CMS shipping methods, carrier rates, parcel lockers, and country rules',
 't3_mod_shipping_methods_records', 'sshp', 'id', '[1,3]', 1, 1),
(136, 'crud', 'cms_payment_methods', 'Payment Methods', '/settings/payment-methods',
 '/api/v1/engine/cms_payment_methods/list', 'bi bi-credit-card-2-front', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'CMS payment methods, gateways, fees, B2B credit rules, and IBAN accounts',
 't3_mod_payment_methods_records', 'spay', 'id', '[1,3]', 1, 1),
(137, 'dynamic', 'cms_returns', 'Consumer Returns', '/cms/account/returns',
 '/api/v1/cms/returns', 'bi bi-arrow-return-left', '1.0.0', 0, 0, 0, 'list', 3, 'cms',
 'CMS consumer returns mirror synchronized with Workspace (disabled for CMS self-service)',
 't3_mod_returns_records', 'sret', 'id', '[]', 1, 1),
(138, 'dynamic', 'cms_complaints', 'RMA Complaints', '/cms/account/complaints',
 '/api/v1/cms/complaints', 'bi bi-wrench-adjustable', '1.0.0', 1, 0, 0, 'list', 3, 'cms',
 'CMS RMA product defect and warranty complaints',
 't3_mod_complaints_records', 'srma', 'id', '[]', 1, 1),
(139, 'dynamic', 'cms_quotes', 'B2B RFQ Quotes', '/cms/account/quotes',
 '/api/v1/cms/b2b/rfq', 'bi bi-file-earmark-spreadsheet', '1.0.0', 1, 0, 0, 'list', 3, 'cms',
 'CMS B2B Request-for-Quote commercial offers',
 't3_mod_quotes_records', 'srfq', 'id', '[]', 1, 1),
(140, 'dynamic', 'cms_digital_deliveries', 'Digital Deliveries', '/cms/account/downloads',
 '/api/v1/cms/digitals', 'bi bi-cloud-arrow-down', '1.0.0', 1, 0, 0, 'list', 3, 'cms',
 'CMS digital software licenses and downloadable entitlements',
 't3_mod_digital_deliveries_records', 'sdig', 'id', '[]', 1, 1),
(141, 'crud', 'cms_invoices', 'Invoices', '/cms/account/invoices',
 '/api/v1/engine/cms_invoices/list', 'bi bi-receipt-cutoff', '1.0.0', 0, 1, 1, 'list', 3, 'cms',
 'CMS customer account invoices and visualizations (disabled by default)',
 't3_mod_invoices_records', 'sinv', 'id', '[]', 1, 1),
(142, 'crud', 'cms_tickets', 'Support Tickets', '/cms/account/tickets',
 '/api/v1/cms/account/tickets', 'bi bi-life-preserver', '1.0.0', 1, 0, 0, 'list', 3, 'cms',
 'Unified CMS customer support tickets, returns, and RMA claims synchronized with Workspace',
 't3_mod_tickets_records', 'stck', 'id', '[]', 1, 1),
(146, 'crud', 'cms_forms', 'CMS Forms', '/cms/newsletter/unsubscribe',
 '/api/v1/engine/cms_forms/list', 'bi bi-ui-checks-grid', '1.0.0', 1, 0, 0, 'list', 3, 'cms',
 'CMS CMS form submissions, GDPR consent snapshots, DOI tokens, and conversion counters',
 't3_mod_form_submissions_records', 'sfrm', 'id', '[]', 1, 1),
(1050, 'crud', 'notifications', 'Notifications', '/notifications',
 '/api/v1/engine/notifications/list', 'bi bi-bell', '2.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Scheduled notifications, promo banners, and system alerts',
 't3_mod_notifications_records', 'ntf', 'id', '[]', 1, 1),
(6, 'log', 'logs_cron', 'Cron Logs', '/logs/cron',
 '/api/v1/engine/logs_cron/list', 'bi bi-cpu', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Background task runner execution logs', 't3_logs_cron_records', 'lc', 'id', '[1]', 1, 1),
(7, 'crud', 'automation_cron', 'CRON', '/automation/cron',
 '/api/v1/engine/automation_cron/list', 'bi bi-clock-history', '1.0.0', 1, 1, 0, 'tree', 3, 'cms',
 'Scheduled cron task manager', 't3_mod_cron_records', 'c', 'id', '[1]', 1, 1),
(20, 'crud', 'automation_queue', 'Task Queue', '/automation/queue',
 '/api/v1/engine/automation_queue/list', 'bi bi-stack', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Background task processing queue monitor', 't3_mod_queue_records', 'q', 'id', '[1]', 1, 1),
(21, 'crud', 'mail_smtp', 'SMTP Servers', '/mail/smtp',
 '/api/v1/engine/mail_smtp/list', 'bi bi-server', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Outgoing SMTP mail servers configuration', 't3_mod_mail_smtp_records', 'ms', 'id', '[1]', 1, 1),
(23, 'crud', 'mail_queue', 'Email Queue', '/mail/queue',
 '/api/v1/engine/mail_queue/list', 'bi bi-envelope-paper', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Outgoing email dispatch queue and audit', 't3_mod_mail_queue_records', 'mq', 'id', '[1]', 1, 1),
(45, 'log', 'logs_api', 'API Logs', '/system/logs-api',
 '/api/v1/engine/logs_api/list', 'bi bi-activity', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'REST/HTMX API requests performance registry', 't3_logs_api_requests_records', 'lapi', 'id', '[1]', 1, 1),
(1062, 'log', 'sync_monitor', 'Sync Logs', '/logs/sync',
 '/api/v1/engine/sync_monitor/list', 'bi bi-arrow-repeat', '1.0.0', 1, 1, 0, 'list', 3, 'cms',
 'REST API Sync Audit Logs', 't3_mod_sync_monitor_records', 'mon', 'id', '[1]', 1, 1),
(53, 'crud', 'mail_servers', 'Mail Servers', '/mail/servers',
 '/api/v1/engine/mail_servers/list', 'bi bi-hdd-network', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Mail servers and relay connections', 't3_mod_mail_servers_records', 'msrv', 'id', '[1]', 1, 1),
(55, 'log', 'user_password_resets', 'Password Reset', '/security/password-resets',
 '/api/v1/engine/user_password_resets/list', 'bi bi-shield-lock', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Password reset token audit registry', 't3_mod_user_password_resets_records', 'upr', 'id', '[1]', 1, 1),
(65, 'crud', 'workflows', 'Workflows', '/automation/workflows',
 '/api/v1/engine/workflows/list', 'bi bi-diagram-3-fill', '1.0.0', 1, 1, 1, 'list', 3, 'cms',
 'Automation workflow and trigger engine', 't3_mod_workflows_records', 'wf', 'id', '[1]', 1, 1),
(270, 'crud', 'account_lockouts', 'Account Lockouts', '/security/lockouts',
 '/api/v1/engine/account_lockouts/list', 'bi bi-shield-slash', '1.1.0', 1, 1, 1, 'list', 3, 'cms',
 'User account security lockout registry and incident monitoring', 't3_sys_account_lockouts', 'lck', 'id', '[1]', 1, 1)
ON DUPLICATE KEY UPDATE
  `type` = VALUES(`type`),
  `name` = VALUES(`name`),
  `label` = VALUES(`label`),
  `route_url` = VALUES(`route_url`),
  `api_endpoint` = VALUES(`api_endpoint`),
  `icon_class` = VALUES(`icon_class`),
  `has_list` = VALUES(`has_list`),
  `has_grid` = VALUES(`has_grid`),
  `description` = VALUES(`description`),
  `version` = VALUES(`version`),
  `table_name` = VALUES(`table_name`),
  `tier_id` = VALUES(`tier_id`),
  `tier` = VALUES(`tier`);

UPDATE `t3_core_module_records`
SET `has_list` = 0, `has_grid` = 0
WHERE `id` IN (129, 142, 146) OR `name` IN ('cms_inquiries', 'cms_tickets', 'cms_forms');

UPDATE `t3_core_module_records`
SET `is_active` = 0,
    `description` = 'CMS consumer returns mirror synchronized with Workspace (disabled for CMS self-service)'
WHERE `id` = 137 AND `name` = 'cms_returns';

UPDATE `t3_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":"avatar_url","title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","username","timezone"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'users';

UPDATE `t3_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":null,"title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","address_city"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'cms_contacts';

UPDATE `t3_core_module_records`
SET `type` = 'dynamic'
WHERE `name` IN ('cms_catalog', 'cms_cart');

UPDATE `t3_core_module_records`
SET `has_list` = 0, `has_grid` = 0
WHERE `name` = 'cms_cart';

UPDATE `t3_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_create":true}')
)
WHERE `name` IN (
    'automation_queue', 'cms_companies', 'cms_contacts', 'cms_orders',
    'cms_inquiries', 'cms_tickets', 'cms_forms'
);

UPDATE `t3_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_edit":true}')
)
WHERE `name` = 'cms_forms';

UPDATE `t3_core_module_records`
SET `is_configuration` = 1, `is_panel_managed` = 1
WHERE `id` IN (6, 7, 20, 21, 23, 45, 53, 55, 65, 270, 1062);

UPDATE `t3_core_module_records`
SET `has_grid` = 0, `has_tree` = 1, `default_view` = 'tree'
WHERE `id` = 7 AND `name` = 'automation_cron';


