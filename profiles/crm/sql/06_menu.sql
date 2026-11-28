-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile Menu: user (Target Tier 3: SaaS CRM Business Application Hierarchy)
-- ============================================================================

INSERT INTO `c_core_menu_records` (
    `id`, `parent_id`, `target_tier_id`, `module_name`, `type`, `label`, `route_url`,
    `icon_class`, `sort_order`, `is_active`, `created_by`, `owner`
) VALUES
    -- 0. User Root Header
    (3010, NULL, 3, 'root_user', 'header', 'Menu', NULL, 'bi bi-menu-button-wide', 10, 1, 1, 1),

    -- 1. Workspace (Dashboard, Calendar, Work Time, Documents, Mail)
    (3100, 3010, 3, 'group_desktop', 'group', 'Workspace', NULL, 'bi bi-grid-1x2', 100, 1, 1, 1),
    (3110, 3100, 3, 'dashboard', 'view', 'Dashboard', '/dashboard', 'bi bi-speedometer2', 10, 1, 1, 1),
    (3120, 3100, 3, 'calendar', 'view', 'Calendar', '/calendar', 'bi bi-calendar3', 20, 1, 1, 1),
    (3130, 3100, 3, 'work_time', 'view', 'Work Time', '/work-time', 'bi bi-stopwatch', 30, 1, 1, 1),
    (3140, 3100, 3, 'documents', 'view', 'Documents',
     '/documents', 'bi bi-file-earmark-richtext', 40, 1, 1, 1),
    (3150, 3100, 3, 'webmail', 'view', 'Mail', '/mail', 'bi bi-inboxes', 50, 1, 1, 1),
    (3155, 3100, 3, 'mail_reputation', 'view', 'Mail Reputation', '/mail/reputation',
     'bi bi-shield-check', 55, 1, 1, 1),
    (3160, 3100, 3, 'maps', 'view', 'Map', '/maps', 'bi bi-geo-alt', 60, 1, 1, 1),
    (3170, 3100, 3, 'notifications', 'view', 'Notifications', '/notifications', 'bi bi-bell', 70, 1, 1, 1),

    -- 2. Companies & Contacts
    (3200, 3010, 3, 'group_companies', 'group', 'Companies & Contacts', NULL, 'bi bi-building', 200, 1, 1, 1),
    (3210, 3200, 3, 'companies', 'view', 'Companies', '/companies', 'bi bi-building', 10, 1, 1, 1),
    (3220, 3200, 3, 'partners', 'view', 'Partners', '/partners', 'bi bi-people', 20, 1, 1, 1),
    (3225, 3200, 3, 'suppliers', 'view', 'Suppliers', '/suppliers', 'bi bi-truck', 25, 1, 1, 1),
    (3230, 3200, 3, 'contacts', 'view', 'Contacts', '/contacts', 'bi bi-person-vcard', 30, 1, 1, 1),

    -- 3. Sales
    (3300, 3010, 3, 'group_sales', 'group', 'Sales', NULL, 'bi bi-briefcase', 300, 1, 1, 1),
    (3305, 3300, 3, 'carts', 'view', 'Carts', '/carts', 'bi bi-cart3', 10, 1, 1, 1),
    (3308, 3300, 3, 'inquiries', 'view', 'Inquiries', '/inquiries', 'bi bi-chat-square-text', 20, 1, 1, 1),
    (3310, 3300, 3, 'opportunities', 'view', 'Opportunities', '/opportunities', 'bi bi-bullseye', 30, 1, 1, 1),
    (3315, 3300, 3, 'group_sales_divider', 'divider', 'Sales Execution', NULL, 'bi bi-hr', 35, 1, 1, 1),
    (3320, 3300, 3, 'quotes', 'view', 'Quotes', '/quotes', 'bi bi-file-earmark-text', 40, 1, 1, 1),
    (3330, 3300, 3, 'orders', 'view', 'Orders', '/orders', 'bi bi-bag-check', 50, 1, 1, 1),
    (3335, 3300, 3, 'invoices', 'view', 'Invoices', '/invoices', 'bi bi-receipt-cutoff', 55, 1, 1, 1),
    (3338, 3300, 3, 'cost_invoices', 'view', 'Purchase Invoices',
     '/cost-invoices', 'bi bi-file-earmark-arrow-down', 58, 1, 1, 1),
    (3339, 3300, 3, 'ksef_sync_logs', 'view', 'KSeF Sync Logs', '/logs/ksef', 'bi bi-cloud-check', 59, 1, 1, 1),
    (3340, 3300, 3, 'process_targets', 'view', 'Process Targets',
     '/process-targets', 'bi bi-flag-fill', 60, 1, 1, 1),

    -- 4. Execution
    (3400, 3010, 3, 'group_delivery', 'group', 'Execution', NULL, 'bi bi-kanban', 400, 1, 1, 1),
    (3410, 3400, 3, 'projects', 'view', 'Projects', '/projects', 'bi bi-kanban', 10, 1, 1, 1),
    (3420, 3400, 3, 'project_stages', 'view', 'Project Stages',
     '/project-stages', 'bi bi-diagram-2', 20, 1, 1, 1),
    (3430, 3400, 3, 'project_tasks', 'view', 'Tasks',
     '/project-tasks', 'bi bi-check2-square', 30, 1, 1, 1),

    -- 5. Support
    (3500, 3010, 3, 'group_support', 'group', 'Support', NULL, 'bi bi-life-preserver', 500, 1, 1, 1),
    (3510, 3500, 3, 'tickets', 'view', 'Tickets', '/tickets', 'bi bi-ticket-detailed', 10, 1, 1, 1),
    (3520, 3500, 3, 'contracts', 'view', 'Contracts',
     '/contracts', 'bi bi-file-earmark-check', 20, 1, 1, 1),
    (3530, 3500, 3, 'knowledge_base', 'view', 'Knowledge Base',
     '/knowledge-base', 'bi bi-journal-bookmark', 30, 1, 1, 1),

    -- 6. Products & Services
    (3600, 3010, 3, 'group_catalog', 'group', 'Products & Services', NULL, 'bi bi-box-seam', 600, 1, 1, 1),
    (3610, 3600, 3, 'products', 'view', 'Products', '/products', 'bi bi-box-seam', 10, 1, 1, 1),
    (3620, 3600, 3, 'services', 'view', 'Services', '/services', 'bi bi-tools', 20, 1, 1, 1),
    (3622, 3600, 3, 'digitals', 'view', 'Digitals', '/digitals', 'bi bi-cloud-check', 22, 1, 1, 1),
    (3625, 3600, 3, 'categories', 'view', 'Categories', '/categories', 'bi bi-diagram-3', 25, 1, 1, 1),
    (3630, 3600, 3, 'sold_items', 'view', 'Sold Items',
     '/sold-items', 'bi bi-box-arrow-up-right', 30, 1, 1, 1),

    -- 7. Marketing
    (3700, 3010, 3, 'group_marketing', 'group', 'Marketing', NULL, 'bi bi-megaphone', 700, 1, 1, 1),
    (3710, 3700, 3, 'newsletter', 'view', 'Newsletter',
     '/newsletter', 'bi bi-envelope-paper', 10, 1, 1, 1),

    -- 8. Store
    (3800, 3010, 3, 'group_shop', 'group', 'Store', NULL, 'bi bi-shop', 800, 1, 1, 1),
    (3820, 3800, 3, 'shop_products', 'view', 'Products & Services', '/products', 'bi bi-box-seam', 20, 1, 1, 1),
    (3825, 3800, 3, 'shop_categories', 'view', 'Categories', '/categories', 'bi bi-diagram-3', 25, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `parent_id` = VALUES(`parent_id`),
    `target_tier_id` = VALUES(`target_tier_id`),
    `module_name` = VALUES(`module_name`),
    `type` = VALUES(`type`),
    `label` = VALUES(`label`),
    `route_url` = VALUES(`route_url`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = VALUES(`is_active`);
