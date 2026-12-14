-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile Menu: Central Navigation Hierarchy with Target Tier Segregation
-- ============================================================================

INSERT INTO `p_core_menu_records` (
    `id`, `parent_id`, `target_tier_id`, `module_name`, `type`, `label`, `route_url`,
    `icon_class`, `sort_order`, `is_active`, `created_by`, `owner`
) VALUES
    -- ========================================================================
    -- TARGET TIER 1: PLATFORM (Control Plane & Infrastructure Management)
    -- ========================================================================
    (10, NULL, 1, 'root_platform', 'header', 'Menu', NULL, 'bi bi-menu-button-wide', 10, 1, 1, 1),

    -- 1. Dashboard (direct item without parent group)
    (110, 10, 1, 'dashboard', 'view', 'Dashboard', '/dashboard', 'bi bi-speedometer2', 10, 1, 1, 1),

    -- 2. Permissions (Identity & Authorization Modules)
    (200, 10, 1, 'group_permissions', 'group', 'Permissions', NULL, 'bi bi-shield-lock', 200, 1, 1, 1),
    (210, 200, 1, 'system_structure', 'view', 'Structure', '/structure', 'bi bi-diagram-3', 10, 1, 1, 1),
    (220, 200, 1, 'users', 'view', 'Users',
     '/users', 'bi bi-people', 20, 1, 1, 1),
    (230, 200, 1, 'system_access', 'view', 'Access Rules', '/system/access', 'bi bi-shield-lock-fill', 30, 1, 1, 1),
    (240, 200, 1, 'system_profiles', 'view', 'Profiles', '/system/profiles', 'bi bi-person-badge', 40, 1, 1, 1),
    (245, 200, 1, 'system_sharing', 'view', 'Sharing', '/system/sharing', 'bi bi-share-fill', 45, 1, 1, 1),
    (250, 200, 1, 'impersonation', 'view', 'Impersonation',
     '/system/impersonation', 'bi bi-arrow-left-right', 50, 1, 1, 1),
    (295, 200, 1, 'system_api', 'view', 'API Accounts', '/system/api', 'bi bi-key-fill', 55, 1, 1, 1),

    -- 3. Security
    (260, 10, 1, 'group_security', 'group', 'Security', NULL, 'bi bi-shield-check', 250, 1, 1, 1),
    (270, 260, 1, 'account_lockouts', 'view', 'Account Lockouts',
     '/security/lockouts', 'bi bi-shield-slash', 10, 1, 1, 1),
    (280, 260, 1, 'user_password_resets', 'view', 'Password Resets',
     '/security/password-resets', 'bi bi-key', 20, 1, 1, 1),
    (285, 260, 1, 'sso_providers', 'view', 'SSO Providers',
     '/security/sso-providers', 'bi bi-person-check', 30, 1, 1, 1),

    -- 4. Server
    (300, 10, 1, 'group_server', 'group', 'Server', NULL, 'bi bi-server', 300, 1, 1, 1),
    (310, 300, 1, 'settings_parameters', 'view', 'Parameters', '/settings/parameters', 'bi bi-sliders2', 10, 1, 1, 1),
    (320, 300, 1, 'about_requirements', 'view', 'Requirements', '/about/requirements', 'bi bi-cpu', 20, 1, 1, 1),
    (335, 300, 1, 'server_instances', 'view', 'Instances', '/server/instances', 'bi bi-hdd-network', 35, 1, 1, 1),
    (340, 300, 1, 'system_debugging', 'view', 'Debugging', '/system/debugging', 'bi bi-bug', 40, 1, 1, 1),

    -- 5. System
    (400, 10, 1, 'group_system', 'group', 'System', NULL, 'bi bi-boxes', 400, 1, 1, 1),
    (410, 400, 1, 'system_modules', 'view', 'Modules', '/system/modules', 'bi bi-boxes', 10, 1, 1, 1),
    (420, 400, 1, 'system_fields', 'view', 'Fields', '/system/fields', 'bi bi-list-columns', 20, 1, 1, 1),
    (430, 400, 1, 'system_picklists', 'view', 'Picklists', '/system/picklists', 'bi bi-bookmark-star', 30, 1, 1, 1),
    (435, 400, 1, 'system_tags', 'view', 'Tags', '/system/tags', 'bi bi-tags', 35, 1, 1, 1),
    (440, 400, 1, 'system_prefixes', 'view', 'Prefixes', '/system/prefixes', 'bi bi-123', 40, 1, 1, 1),
    (450, 400, 1, 'system_sections', 'view', 'Sections', '/system/sections', 'bi bi-layout-split', 50, 1, 1, 1),
    (460, 400, 1, 'system_filters', 'view', 'Filters', '/system/filters', 'bi bi-funnel', 60, 1, 1, 1),
    (470, 400, 1, 'system_actions', 'view', 'Actions', '/system/actions', 'bi bi-lightning-charge', 70, 1, 1, 1),
    (480, 400, 1, 'system_uitypes', 'view', 'Uitype', '/system/uitypes', 'bi bi-ui-checks', 80, 1, 1, 1),

    -- 6. Relations
    (500, 10, 1, 'group_relations', 'group', 'Relations', NULL, 'bi bi-intersect', 500, 1, 1, 1),
    (510, 500, 1, 'system_relations_1m', 'view', '1:M Relations',
     '/system/relations-1m', 'bi bi-link-45deg', 10, 1, 1, 1),
    (520, 500, 1, 'system_relations_mm', 'view', 'M:M Relations',
     '/system/relations-mm', 'bi bi-intersect', 20, 1, 1, 1),
    (530, 500, 1, 'system_relations_grid', 'view', 'Grid Relations',
     '/system/relations-grid', 'bi bi-grid-3x3-gap', 30, 1, 1, 1),

    -- 7. Navigation & Appearance (Menu, Templates, Plugins, Categories, Pages)
    (600, 10, 1, 'group_navigation', 'group', 'Navigation & Appearance',
     NULL, 'bi bi-layout-sidebar-inset', 600, 1, 1, 1),
    (605, 600, 1, 'system_menu', 'view', 'Menu', '/system/menu', 'bi bi-menu-button-wide', 5, 1, 1, 1),
    (608, 600, 1, 'view_templates', 'view', 'Templates',
     '/system/view-templates', 'bi bi-layout-text-window-reverse', 8, 1, 1, 1),
    (609, 600, 1, 'layout_widgets', 'view', 'Plugins',
     '/system/widgets-layout', 'bi bi-plug', 9, 1, 1, 1),
    (630, 600, 1, 'categories', 'view', 'Categories', '/categories', 'bi bi-diagram-3', 30, 1, 1, 1),
    (640, 600, 1, 'shop_pages', 'view', 'Pages',
     '/shop-pages', 'bi bi-file-earmark-richtext', 40, 1, 1, 1),

    -- 7B. Widgets (Grid, Record, Record Views)
    (650, 10, 1, 'group_widgets', 'group', 'Widgets', NULL, 'bi bi-window-stack', 650, 1, 1, 1),
    (610, 650, 1, 'system_widgets', 'view', 'Widgets - Grid', '/system/widgets', 'bi bi-grid-1x2', 10, 1, 1, 1),
    (620, 650, 1, 'system_widgets_record', 'view', 'Widgets - Record',
     '/system/widgets-record', 'bi bi-window-stack', 20, 1, 1, 1),
    (622, 650, 1, 'system_record_views', 'view', 'Record Views',
     '/system/record-views', 'bi bi-columns-gap', 22, 1, 1, 1),

    -- 8. Mail
    (700, 10, 1, 'group_mail', 'group', 'Mail', NULL, 'bi bi-envelope', 700, 1, 1, 1),
    (710, 700, 1, 'mail_servers', 'view', 'Mail Servers', '/mail/servers', 'bi bi-hdd-network', 10, 1, 1, 1),
    (720, 700, 1, 'mail_smtp', 'view', 'SMTP Servers', '/mail/smtp', 'bi bi-server', 20, 1, 1, 1),
    (735, 700, 1, 'user_mailboxes', 'view', 'Mailboxes',
     '/mailboxes', 'bi bi-inboxes', 30, 1, 1, 1),
    (740, 700, 1, 'mail_queue', 'view', 'Email Queue', '/mail/queue', 'bi bi-envelope-paper', 40, 1, 1, 1),
    (745, 700, 1, 'mail_reputation', 'view', 'Mail Reputation',
     '/mail/reputation', 'bi bi-shield-check', 45, 1, 1, 1),

    -- 8B. Finance
    (750, 10, 1, 'group_finance', 'group', 'Finance', NULL, 'bi bi-cash-coin', 750, 1, 1, 1),
    (760, 750, 1, 'currencies', 'view', 'Currencies',
     '/settings/currencies', 'bi bi-currency-exchange', 10, 1, 1, 1),
    (770, 750, 1, 'taxes', 'view', 'Taxes & VAT',
     '/settings/taxes', 'bi bi-receipt-cutoff', 20, 1, 1, 1),
    (780, 750, 1, 'discounts', 'view', 'Discounts & Offers',
     '/settings/discounts', 'bi bi-percent', 30, 1, 1, 1),
    (785, 750, 1, 'shop_shipping_methods', 'view', 'Shipping Methods',
     '/settings/shipping-methods', 'bi bi-truck', 40, 1, 1, 1),
    (790, 750, 1, 'shop_payment_methods', 'view', 'Payment Methods',
     '/settings/payment-methods', 'bi bi-credit-card-2-front', 50, 1, 1, 1),

    -- 9. Settings
    (800, 10, 1, 'group_settings', 'group', 'Settings', NULL, 'bi bi-gear', 800, 1, 1, 1),
    (820, 800, 1, 'system_languages', 'view', 'Languages', '/system/languages', 'bi bi-translate', 20, 1, 1, 1),
    (830, 800, 1, 'data_mapping', 'view', 'Data Mapping',
     '/settings/data-mapping', 'bi bi-bezier2', 30, 1, 1, 1),

    -- 9B. Tools
    (150, 10, 1, 'group_tools', 'group', 'Tools', NULL, 'bi bi-tools', 850, 1, 1, 1),
    (120, 150, 1, 'maps', 'view', 'Map', '/maps', 'bi bi-geo-alt', 10, 1, 1, 1),

    -- 10. Templates & Builders
    (900, 10, 1, 'group_templates', 'group', 'Templates & Builders', NULL, 'bi bi-magic', 900, 1, 1, 1),
    (910, 900, 1, 'mail_templates', 'view', 'Email Templates', '/mail/templates', 'bi bi-envelope-paper', 10, 1, 1, 1),
    (920, 900, 1, 'pdf_templates', 'view', 'PDF Templates', '/pdf-templates', 'bi bi-file-earmark-pdf', 20, 1, 1, 1),

    -- 11. Automation
    (1000, 10, 1, 'group_automation', 'group', 'Automation', NULL, 'bi bi-robot', 1000, 1, 1, 1),
    (1010, 1000, 1, 'automation_cron', 'view', 'CRON', '/automation/cron', 'bi bi-clock-history', 10, 1, 1, 1),
    (1020, 1000, 1, 'workflows', 'view', 'Workflow', '/automation/workflows', 'bi bi-diagram-3-fill', 20, 1, 1, 1),
    (1025, 1000, 1, 'checklist', 'view', 'Checklist', '/automation/checklist', 'bi bi-list-check', 25, 1, 1, 1),
    (1030, 1000, 1, 'integrations', 'view', 'Integrations',
     '/automation/integrations', 'bi bi-plug', 30, 1, 1, 1),
    (1040, 1000, 1, 'automation_queue', 'view', 'Task Queue',
     '/automation/queue', 'bi bi-stack', 40, 1, 1, 1),
    (1050, 1000, 1, 'notifications', 'view', 'Notifications',
     '/system/notifications', 'bi bi-bell', 50, 1, 1, 1),

    -- 12. Audit & Logs
    (1100, 10, 1, 'group_audit_logs', 'group', 'Audit & Logs', NULL, 'bi bi-shield-check', 1100, 1, 1, 1),
    (1110, 1100, 1, 'logs_api', 'view', 'API Logs', '/system/logs-api', 'bi bi-activity', 10, 1, 1, 1),
    (1062, 1100, 1, 'sync_monitor', 'view', 'Sync Logs',
     '/logs/sync', 'bi bi-arrow-repeat', 15, 1, 1, 1),
    (1063, 1100, 1, 'ksef_sync_logs', 'view', 'KSeF Logs',
     '/logs/ksef', 'bi bi-cloud-check', 18, 1, 1, 1),
    (1064, 1100, 1, 'mail_reputation_events', 'view', 'Mail Reputation Events',
     '/logs/mail-reputation', 'bi bi-journal-medical', 19, 1, 1, 1),
    (1120, 1100, 1, 'logs_auth', 'view', 'Auth Logs', '/logs/auth', 'bi bi-journal-text', 20, 1, 1, 1),
    (1130, 1100, 1, 'logs_sessions', 'view', 'Session Logs', '/logs/sessions', 'bi bi-clock-history', 30, 1, 1, 1),
    (1140, 1100, 1, 'logs_cron', 'view', 'CRON Logs', '/logs/cron', 'bi bi-cpu', 40, 1, 1, 1),
    (1150, 1100, 1, 'logs_audit_create', 'view', 'Audit: Create',
     '/logs/audit/create', 'bi bi-plus-circle', 50, 1, 1, 1),
    (1160, 1100, 1, 'logs_audit_read', 'view', 'Audit: Read',
     '/logs/audit/read', 'bi bi-eye', 60, 1, 1, 1),
    (1170, 1100, 1, 'logs_audit_update', 'view', 'Audit: Update',
     '/logs/audit/update', 'bi bi-pencil-square', 70, 1, 1, 1),
    (1180, 1100, 1, 'logs_audit_delete', 'view', 'Audit: Delete',
     '/logs/audit/delete', 'bi bi-trash', 80, 1, 1, 1),
    (1190, 1100, 1, 'logs_audit_actions', 'view', 'Action Audit',
     '/logs/audit/actions', 'bi bi-lightning-charge', 90, 1, 1, 1),
    (1195, 1100, 1, 'logs_audit_guest', 'view', 'Audit: Guest',
     '/logs/audit/guest', 'bi bi-person-walking', 95, 1, 1, 1),
    (1196, 1100, 1, 'logs_ai_chat', 'view', 'AI Chat Logs',
     '/logs/ai-chat', 'bi bi-stars', 96, 1, 1, 1),

    -- 13. About
    (1200, 10, 1, 'group_about', 'group', 'About', NULL, 'bi bi-info-circle', 1200, 1, 1, 1),
    (1210, 1200, 1, 'about_licenses', 'view', 'License', '/about/licenses', 'bi bi-file-earmark-code', 10, 1, 1, 1),
    (1220, 1200, 1, 'about_libraries', 'view', 'Libraries', '/about/libraries', 'bi bi-collection', 20, 1, 1, 1),
    (330, 1200, 1, 'system_updates', 'view', 'Updates', '/system/updates', 'bi bi-cloud-arrow-up', 30, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `parent_id` = VALUES(`parent_id`),
    `target_tier_id` = VALUES(`target_tier_id`),
    `type` = VALUES(`type`),
    `module_name` = VALUES(`module_name`),
    `label` = VALUES(`label`),
    `route_url` = VALUES(`route_url`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;

UPDATE `p_core_menu_records`
SET `target_type` = 'module_workspace', `view_access` = 'authenticated'
WHERE `target_tier_id` = 1 AND `id` < 2000 AND `type` = 'view' AND `target_type` = 'module_view';

UPDATE `p_core_menu_records`
SET `is_home` = 1, `target_type` = 'module_workspace', `template_id` = 5
WHERE `id` = 110
  AND NOT EXISTS (
      SELECT 1 FROM (
          SELECT `id` FROM `p_core_menu_records`
          WHERE `target_tier_id` = 1 AND `is_home` = 1 AND `id` != 110
      ) AS `existing_home`
  );
