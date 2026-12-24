-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Profile Shop: Modules Configuration
-- ============================================================================

INSERT INTO `s_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `tier_id`, `tier`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `created_by`, `owner`)
VALUES
(120, 'crud', 'shop_products', 'Store Products', '/shop/products',
 '/api/v1/engine/shop_products/list', 'bi bi-box-seam', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Catalog of products available for online sale', 's_mod_products_records',
 'sprod', 'id', '[]', 1, 1),
(121, 'crud', 'shop_services', 'Store Services', '/shop/services',
 '/api/v1/engine/shop_services/list', 'bi bi-tools', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Catalog of services available for online sale', 's_mod_services_records',
 'sserv', 'id', '[]', 1, 1),
(122, 'crud', 'shop_categories', 'Categories', '/shop/categories',
 '/api/v1/engine/shop_categories/list', 'bi bi-diagram-3', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Store taxonomy and category structure', 's_mod_categories_records',
 'scat', 'id', '[]', 1, 1),
(123, 'crud', 'shop_orders', 'Orders', '/shop/orders',
 '/api/v1/engine/shop_orders/list', 'bi bi-bag-check', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Store order log and fulfillment management', 's_mod_orders_records',
 'sord', 'id', '[]', 1, 1),
(124, 'dynamic', 'shop_cart', 'Cart', '/shop/cart',
 '/api/v1/engine/shop_cart/list', 'bi bi-cart3', '1.0.0', 1, 0, 0, 'list', 4, 'shop',
 'Active guest and customer shopping cart sessions', 's_mod_cart_records',
 'scrt', 'id', '[]', 1, 1),
(125, 'crud', 'users', 'Users', '/users',
 '/api/v1/engine/users/list', 'bi bi-people', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Registered B2B and B2C customers in the online store', 's_mod_users_records',
 'susr', 'id', '[1,4]', 1, 1),
(126, 'crud', 'shop_companies', 'Companies (B2B)', '/shop/companies',
 '/api/v1/engine/shop_companies/list', 'bi bi-building', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'B2B purchasing companies synchronized with CRM', 's_mod_companies_records',
 'scmp', 'id', '[]', 1, 1),
(127, 'crud', 'shop_contacts', 'Contacts (B2C)', '/shop/contacts',
 '/api/v1/engine/shop_contacts/list', 'bi bi-person-vcard', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'B2C private customers synchronized with CRM', 's_mod_contacts_records',
 'scnt', 'id', '[]', 1, 1),
(129, 'crud', 'shop_inquiries', 'Product Inquiries', '/shop/account/inquiries',
 '/api/v1/engine/shop_inquiries/list', 'bi bi-chat-square-text', '1.1.0', 1, 0, 0, 'list', 4, 'shop',
 'Storefront customer product inquiries and conversations', 's_mod_product_chats_records',
 'sinq', 'id', '[]', 1, 1),
(130, 'crud', 'shop_newsletter', 'Storefront Newsletter', '/shop/newsletter/unsubscribe',
 '/api/v1/engine/shop_newsletter/list', 'bi bi-envelope-paper', '2.0.0', 1, 0, 0, 'list', 4, 'shop',
 'Storefront newsletter consent event ledger scoped per user owner and DOI tokens',
 's_mod_newsletter_records', 'snwl', 'id', '[]', 1, 1),
(131, 'dynamic', 'shop_reviews', 'Reviews', '/shop/reviews',
 '/api/v1/shop/reviews', 'bi bi-star', '1.0.0', 1, 0, 0, 'list', 4, 'shop',
 'Storefront customer reviews and ratings management', 's_mod_reviews_records',
 'rev', 'id', '[]', 1, 1),
(132, 'dynamic', 'dashboard', 'Dashboard', '/dashboard',
 '/api/v1/engine/dashboard/list', 'bi bi-speedometer2', '1.0.0', 1, 0, 1, 'grid', 4, 'shop',
 'Shop storefront operations and analytics dashboard', NULL, NULL, 'id', '[1,4]', 1, 1),
(134, 'dynamic', 'shop_checkout', 'Shop Checkout', '/checkout',
 '/api/v1/shop/checkout', 'bi bi-credit-card', '1.0.0', 1, 0, 0, 'list', 4, 'shop',
 'Storefront checkout, B2B/B2C order placement and confirmations', 's_mod_orders_records',
 'ord', 'id', '[]', 1, 1),
(135, 'crud', 'shop_shipping_methods', 'Shipping Methods', '/settings/shipping-methods',
 '/api/v1/engine/shop_shipping_methods/list', 'bi bi-truck', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Storefront shipping methods, carrier rates, parcel lockers, and country rules',
 's_mod_shipping_methods_records', 'sshp', 'id', '[1,4]', 1, 1),
(136, 'crud', 'shop_payment_methods', 'Payment Methods', '/settings/payment-methods',
 '/api/v1/engine/shop_payment_methods/list', 'bi bi-credit-card-2-front', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Storefront payment methods, gateways, fees, B2B credit rules, and IBAN accounts',
 's_mod_payment_methods_records', 'spay', 'id', '[1,4]', 1, 1),
(137, 'dynamic', 'shop_returns', 'Consumer Returns', '/shop/account/returns',
 '/api/v1/shop/returns', 'bi bi-arrow-return-left', '1.0.0', 0, 0, 0, 'list', 4, 'shop',
 'Storefront consumer returns mirror synchronized with CRM (disabled for storefront self-service)',
 's_mod_returns_records', 'sret', 'id', '[]', 1, 1),
(138, 'dynamic', 'shop_complaints', 'RMA Complaints', '/shop/account/complaints',
 '/api/v1/shop/complaints', 'bi bi-wrench-adjustable', '1.0.0', 1, 0, 0, 'list', 4, 'shop',
 'Storefront RMA product defect and warranty complaints',
 's_mod_complaints_records', 'srma', 'id', '[]', 1, 1),
(139, 'dynamic', 'shop_quotes', 'B2B RFQ Quotes', '/shop/account/quotes',
 '/api/v1/shop/b2b/rfq', 'bi bi-file-earmark-spreadsheet', '1.0.0', 1, 0, 0, 'list', 4, 'shop',
 'Storefront B2B Request-for-Quote commercial offers',
 's_mod_quotes_records', 'srfq', 'id', '[]', 1, 1),
(140, 'dynamic', 'shop_digital_deliveries', 'Digital Deliveries', '/shop/account/downloads',
 '/api/v1/shop/digitals', 'bi bi-cloud-arrow-down', '1.0.0', 1, 0, 0, 'list', 4, 'shop',
 'Storefront digital software licenses and downloadable entitlements',
 's_mod_digital_deliveries_records', 'sdig', 'id', '[]', 1, 1),
(141, 'crud', 'shop_invoices', 'Invoices', '/shop/account/invoices',
 '/api/v1/engine/shop_invoices/list', 'bi bi-receipt-cutoff', '1.0.0', 0, 1, 1, 'list', 4, 'shop',
 'Storefront customer account invoices and visualizations (disabled by default)',
 's_mod_invoices_records', 'sinv', 'id', '[]', 1, 1),
(142, 'crud', 'shop_tickets', 'Support Tickets', '/shop/account/tickets',
 '/api/v1/shop/account/tickets', 'bi bi-life-preserver', '1.0.0', 1, 0, 0, 'list', 4, 'shop',
 'Unified storefront customer support tickets, returns, and RMA claims synchronized with CRM',
 's_mod_tickets_records', 'stck', 'id', '[]', 1, 1),
(144, 'crud', 'shop_leads', 'B2B Lead Submissions', '/shop-leads',
 '/api/v1/engine/shop_leads/list', 'bi bi-person-plus', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Storefront B2B lead and partner inquiry submissions synchronized with CRM via Panel',
 's_mod_lead_submissions_records', 'sled', 'id', '[1,4]', 1, 1),
(58, 'crud', 'mail_reputation', 'Mail Reputation', '/mail/reputation',
 '/api/v1/engine/mail_reputation/list', 'bi bi-shield-check', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Storefront sender domain and IP reputation registry',
 's_mod_mail_reputation_records', 'mrep', 'id', '[]', 1, 1),
(59, 'log', 'mail_reputation_events', 'Mail Reputation Events', '/logs/mail-reputation',
 '/api/v1/engine/mail_reputation_events/list', 'bi bi-journal-medical', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Storefront sender reputation telemetry and audit events',
 's_logs_mail_reputation_records', 'mrepe', 'id', '[]', 1, 1),
(1050, 'crud', 'notifications', 'Notifications', '/notifications',
 '/api/v1/engine/notifications/list', 'bi bi-bell', '2.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Scheduled notifications, promo banners, and system alerts',
 's_mod_notifications_records', 'ntf', 'id', '[]', 1, 1),
(94, 'crud', 'categories', 'Categories', '/categories',
 '/api/v1/engine/categories/list', 'bi bi-diagram-3', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Catalog of content, product, and service categories in the system',
 's_mod_categories_records', 'cat', 'id', '[1]', 1, 1),
(6, 'log', 'logs_cron', 'Cron Logs', '/logs/cron',
 '/api/v1/engine/logs_cron/list', 'bi bi-cpu', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Background task runner execution logs', 's_logs_cron_records', 'lc', 'id', '[1]', 1, 1),
(7, 'crud', 'automation_cron', 'CRON', '/automation/cron',
 '/api/v1/engine/automation_cron/list', 'bi bi-clock-history', '1.0.0', 1, 1, 0, 'tree', 4, 'shop',
 'Scheduled cron task manager', 's_mod_cron_records', 'c', 'id', '[1]', 1, 1),
(20, 'crud', 'automation_queue', 'Task Queue', '/automation/queue',
 '/api/v1/engine/automation_queue/list', 'bi bi-stack', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Background task processing queue monitor', 's_mod_queue_records', 'q', 'id', '[1]', 1, 1),
(21, 'crud', 'mail_smtp', 'SMTP Servers', '/mail/smtp',
 '/api/v1/engine/mail_smtp/list', 'bi bi-server', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Outgoing SMTP mail servers configuration', 's_mod_mail_smtp_records', 'ms', 'id', '[1]', 1, 1),
(23, 'crud', 'mail_queue', 'Email Queue', '/mail/queue',
 '/api/v1/engine/mail_queue/list', 'bi bi-envelope-paper', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Outgoing email dispatch queue and audit', 's_mod_mail_queue_records', 'mq', 'id', '[1]', 1, 1),
(45, 'log', 'logs_api', 'API Logs', '/system/logs-api',
 '/api/v1/engine/logs_api/list', 'bi bi-activity', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'REST/HTMX API requests performance registry', 's_logs_api_requests_records', 'lapi', 'id', '[1]', 1, 1),
(53, 'crud', 'mail_servers', 'Mail Servers', '/mail/servers',
 '/api/v1/engine/mail_servers/list', 'bi bi-hdd-network', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Mail servers and relay connections', 's_mod_mail_servers_records', 'msrv', 'id', '[1]', 1, 1),
(55, 'log', 'user_password_resets', 'Password Reset', '/security/password-resets',
 '/api/v1/engine/user_password_resets/list', 'bi bi-shield-lock', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Password reset token audit registry', 's_mod_user_password_resets_records', 'upr', 'id', '[1]', 1, 1),
(65, 'crud', 'workflows', 'Workflows', '/automation/workflows',
 '/api/v1/engine/workflows/list', 'bi bi-diagram-3-fill', '1.0.0', 1, 1, 1, 'list', 4, 'shop',
 'Automation workflow and trigger engine', 's_mod_workflows_records', 'wf', 'id', '[1]', 1, 1),
(270, 'crud', 'account_lockouts', 'Account Lockouts', '/security/lockouts',
 '/api/v1/engine/account_lockouts/list', 'bi bi-shield-slash', '1.1.0', 1, 1, 1, 'list', 4, 'shop',
 'User account security lockout registry and incident monitoring', 's_sys_account_lockouts', 'lck', 'id', '[1]', 1, 1)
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

UPDATE `s_core_module_records`
SET `has_list` = 0, `has_grid` = 0
WHERE `id` IN (129, 130, 142) OR `name` IN ('shop_inquiries', 'shop_newsletter', 'shop_tickets');

UPDATE `s_core_module_records`
SET `is_active` = 0,
    `description` = 'Storefront consumer returns mirror synchronized with CRM (disabled for storefront self-service)'
WHERE `id` = 137 AND `name` = 'shop_returns';

UPDATE `s_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":"avatar_url","title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","username","timezone"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'users';

UPDATE `s_core_module_records`
SET `has_cards` = 1,
    `cards_config_json` = CONCAT(
        '{"avatar_field":null,"title_fields":["first_name","last_name"],',
        '"subtitle_field":"job_title","badge_field":"status",',
        '"body_fields":["email","phone","address_city"],',
        '"density":"standard","show_labels":false,"hide_empty":true,"show_quick_actions":true}'
    )
WHERE `name` = 'shop_contacts';

UPDATE `s_core_module_records`
SET `type` = 'dynamic'
WHERE `name` IN ('shop_catalog', 'shop_cart');

UPDATE `s_core_module_records`
SET `has_list` = 0, `has_grid` = 0
WHERE `name` = 'shop_cart';

UPDATE `s_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_create":true}')
)
WHERE `name` IN (
    'automation_queue', 'shop_companies', 'shop_contacts', 'shop_orders',
    'shop_inquiries', 'shop_leads', 'shop_newsletter', 'shop_tickets'
);

UPDATE `s_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_edit":true}')
)
WHERE `name` = 'shop_newsletter';

UPDATE `s_core_module_records`
SET `is_configuration` = 1, `is_panel_managed` = 1
WHERE `id` IN (6, 7, 20, 21, 23, 45, 53, 55, 65, 270);

UPDATE `s_core_module_records`
SET `has_grid` = 0, `has_tree` = 1, `default_view` = 'tree'
WHERE `id` = 7 AND `name` = 'automation_cron';


