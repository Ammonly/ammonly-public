-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile Modules: helpdesk (Target Tier 2: Customer Helpdesk Module Catalog)
-- ============================================================================

INSERT INTO `h_core_module_records`
(`id`, `type`, `name`, `label`, `route_url`, `api_endpoint`, `icon_class`,
 `version`, `is_active`, `has_list`, `has_grid`, `default_view`, `tier_id`, `tier`,
 `description`, `table_name`, `table_alias`, `primary_key`,
 `allowed_hosts`, `created_by`, `owner`)
VALUES
(32, 'dynamic', 'dashboard', 'Dashboard', '/dashboard',
 '/api/v1/engine/dashboard/list', 'bi bi-speedometer2', '0.0.1', 1, 0, 1, 'grid', 2, 'helpdesk',
 'Helpdesk analytics and KPI monitoring dashboard', NULL, NULL, 'id', '[]', 1, 1),
(2039, 'crud', 'companies', 'Companies', '/companies',
 '/api/v1/engine/companies/list', 'bi bi-building', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Customer companies, branches, and client organizations catalog',
 'h_mod_companies_records', 'cmp', 'id', '[]', 1, 1),
(2051, 'crud', 'contracts', 'Contracts', '/contracts',
 '/api/v1/engine/contracts/list', 'bi bi-file-earmark-check', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Support contracts, service packages, and SLA agreements catalog',
 'h_mod_contracts_records', 'ctr', 'id', '[]', 1, 1),
(2050, 'crud', 'tickets', 'Tickets', '/tickets',
 '/api/v1/engine/tickets/list', 'bi bi-ticket-detailed', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Customer support tickets, technical incidents, and inquiries',
 'h_mod_tickets_records', 'tck', 'id', '[]', 1, 1),
(2085, 'crud', 'comments', 'Comments', '/comments',
 '/api/v1/engine/comments/list', 'bi bi-chat-left-text', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Discussion timeline, internal notes, and communication history',
 'h_mod_comments_records', 'cmm', 'id', '[]', 1, 1),
(2079, 'crud', 'documents', 'Documents', '/documents',
 '/api/v1/engine/documents/list', 'bi bi-file-earmark-text', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Customer service documentation, SLA terms, protocols, and attachments',
 'h_mod_documents_records', 'doc', 'id', '[]', 1, 1),
(2078, 'crud', 'work_time', 'Work Time', '/work-time',
 '/api/v1/engine/work_time/list', 'bi bi-stopwatch', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Logged work time of engineers and specialists on support tickets',
 'h_mod_work_time_records', 'wt', 'id', '[]', 1, 1),
(2092, 'crud', 'sold_items', 'Sold Items', '/sold-items',
 '/api/v1/engine/sold_items/list', 'bi bi-box-arrow-up-right', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Customer allocated sold products, services, and digital entitlements',
 'h_mod_sold_items_records', 'sitm', 'id', '[]', 1, 1),
(2101, 'crud', 'knowledge_base', 'Knowledge Base', '/knowledge-base',
 '/api/v1/engine/knowledge_base/list', 'bi bi-journal-bookmark', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Customer self-service FAQ, troubleshooting guides, and knowledge base articles',
 'h_mod_knowledge_base_records', 'kb', 'id', '[]', 1, 1),
(2109, 'crud', 'process_targets', 'Process Targets', '/process-targets',
 '/api/v1/engine/process_targets/list', 'bi bi-flag-fill', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Declarative SLA and support process KPI targets',
 'h_mod_process_targets_records', 'ptg', 'id', '[]', 1, 1),
(2070, 'crud', 'invoices', 'Invoices', '/invoices',
 '/api/v1/engine/invoices/list', 'bi bi-receipt-cutoff', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Shared customer billing statements and invoice visualizations in Helpdesk portal',
 'h_mod_invoices_records', 'hinv', 'id', '[]', 1, 1),
(58, 'crud', 'mail_reputation', 'Mail Reputation', '/mail/reputation',
 '/api/v1/engine/mail_reputation/list', 'bi bi-shield-check', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Tenant-isolated sender domain and IP reputation registry',
 'h_mod_mail_reputation_records', 'mrep', 'id', '[]', 1, 1),
(59, 'log', 'mail_reputation_events', 'Mail Reputation Events', '/logs/mail-reputation',
 '/api/v1/engine/mail_reputation_events/list', 'bi bi-journal-medical', '1.0.0', 1, 1, 0, 'list', 2, 'helpdesk',
 'Tenant-isolated sender reputation telemetry and audit events',
 'h_logs_mail_reputation_records', 'mrepe', 'id', '[]', 1, 1),
(1050, 'crud', 'notifications', 'Notifications', '/notifications',
 '/api/v1/engine/notifications/list', 'bi bi-bell', '2.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Scheduled notifications, promo banners, and system alerts',
 'h_mod_notifications_records', 'ntf', 'id', '[]', 1, 1),
(94, 'crud', 'categories', 'Categories', '/categories',
 '/api/v1/engine/categories/list', 'bi bi-diagram-3', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Catalog of content, product, and service categories in the system',
 'h_mod_categories_records', 'cat', 'id', '[1]', 1, 1),
(6, 'log', 'logs_cron', 'Cron Logs', '/logs/cron',
 '/api/v1/engine/logs_cron/list', 'bi bi-cpu', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Background task runner execution logs', 'h_logs_cron_records', 'lc', 'id', '[1]', 1, 1),
(7, 'crud', 'automation_cron', 'CRON', '/automation/cron',
 '/api/v1/engine/automation_cron/list', 'bi bi-clock-history', '1.0.0', 1, 1, 0, 'tree', 2, 'helpdesk',
 'Scheduled cron task manager', 'h_mod_cron_records', 'c', 'id', '[1]', 1, 1),
(20, 'crud', 'automation_queue', 'Task Queue', '/automation/queue',
 '/api/v1/engine/automation_queue/list', 'bi bi-stack', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Background task processing queue monitor', 'h_mod_queue_records', 'q', 'id', '[1]', 1, 1),
(21, 'crud', 'mail_smtp', 'SMTP Servers', '/mail/smtp',
 '/api/v1/engine/mail_smtp/list', 'bi bi-server', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Outgoing SMTP mail servers configuration', 'h_mod_mail_smtp_records', 'ms', 'id', '[1]', 1, 1),
(23, 'crud', 'mail_queue', 'Email Queue', '/mail/queue',
 '/api/v1/engine/mail_queue/list', 'bi bi-envelope-paper', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Outgoing email dispatch queue and audit', 'h_mod_mail_queue_records', 'mq', 'id', '[1]', 1, 1),
(45, 'log', 'logs_api', 'API Logs', '/system/logs-api',
 '/api/v1/engine/logs_api/list', 'bi bi-activity', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'REST/HTMX API requests performance registry', 'h_logs_api_requests_records', 'lapi', 'id', '[1]', 1, 1),
(53, 'crud', 'mail_servers', 'Mail Servers', '/mail/servers',
 '/api/v1/engine/mail_servers/list', 'bi bi-hdd-network', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Mail servers and relay connections', 'h_mod_mail_servers_records', 'msrv', 'id', '[1]', 1, 1),
(55, 'log', 'user_password_resets', 'Password Reset', '/security/password-resets',
 '/api/v1/engine/user_password_resets/list', 'bi bi-shield-lock', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Password reset token audit registry', 'h_mod_user_password_resets_records', 'upr', 'id', '[1]', 1, 1),
(65, 'crud', 'workflows', 'Workflows', '/automation/workflows',
 '/api/v1/engine/workflows/list', 'bi bi-diagram-3-fill', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Automation workflow and trigger engine', 'h_mod_workflows_records', 'wf', 'id', '[1]', 1, 1),
(98, 'crud', 'users', 'Users', '/users',
 '/api/v1/engine/users/list', 'bi bi-person-badge', '1.0.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'Helpdesk user accounts management', 'h_mod_users_records', 'husr', 'id', '[1,2]', 1, 1),
(270, 'crud', 'account_lockouts', 'Account Lockouts', '/security/lockouts',
 '/api/v1/engine/account_lockouts/list', 'bi bi-shield-slash', '1.1.0', 1, 1, 1, 'list', 2, 'helpdesk',
 'User account security lockout registry and incident monitoring', 'h_sys_account_lockouts', 'lck', 'id', '[1]', 1, 1)
ON DUPLICATE KEY UPDATE
 `type`          = VALUES(`type`),
 `label`         = VALUES(`label`),
 `icon_class`    = VALUES(`icon_class`),
 `has_list`      = VALUES(`has_list`),
 `has_grid`      = VALUES(`has_grid`),
 `default_view`  = VALUES(`default_view`),
 `description`   = VALUES(`description`),
 `tier_id`       = VALUES(`tier_id`),
 `tier`          = VALUES(`tier`),
 `table_name`    = VALUES(`table_name`),
 `table_alias`   = VALUES(`table_alias`),
 `route_url`     = VALUES(`route_url`),
 `api_endpoint`  = VALUES(`api_endpoint`),
 `is_active`     = 1;

UPDATE `h_core_module_records`
SET `is_configuration` = 1, `is_panel_managed` = 1
WHERE `id` IN (6, 7, 20, 21, 23, 45, 53, 55, 65, 98, 270);

UPDATE `h_core_module_records`
SET `has_grid` = 0, `has_tree` = 1, `default_view` = 'tree'
WHERE `id` = 7 AND `name` = 'automation_cron';

UPDATE `h_core_module_records`
SET `assets_json` = JSON_COMPACT(
    JSON_MERGE_PATCH(COALESCE(NULLIF(`assets_json`, ''), '{}'), '{"disable_engine_create":true}')
)
WHERE `name` = 'automation_queue';
