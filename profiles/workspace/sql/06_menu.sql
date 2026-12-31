-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile Menu: crm (Target Tier 3: SaaS CRM Business Application Hierarchy)
-- ============================================================================

INSERT INTO `t2_core_menu_records` (
    `id`, `parent_id`, `target_tier_id`, `module_name`, `type`, `label`, `route_url`,
    `icon_class`, `sort_order`, `is_active`, `created_by`, `owner`
) VALUES
-- 0. CRM Root Header
(3010, NULL, 2, 'root_workspace', 'header', 'Menu', NULL, 'bi bi-menu-button-wide', 10, 1, 1, 1),
-- 1. Virtual Desk (Wirtualne biurko)
(3100, 3010, 2, 'group_desktop', 'group', 'Virtual Desk', NULL, 'bi bi-grid-1x2', 100, 1, 1, 1),
(3110, 3100, 2, 'dashboard', 'view', 'Dashboard', '/dashboard', 'bi bi-speedometer2', 10, 1, 1, 1),
(3120, 3100, 2, 'calendar', 'view', 'Calendar', '/calendar', 'bi bi-calendar3', 20, 1, 1, 1),
(3130, 3100, 2, 'work_time', 'view', 'Work Time', '/work-time', 'bi bi-stopwatch', 30, 1, 1, 1),
(3140, 3100, 2, 'documents', 'view', 'Documents',
     '/documents', 'bi bi-file-earmark-richtext', 50, 1, 1, 1),
-- 2. Companies & Contacts (Firmy i kontakty)
(3200, 3010, 2, 'group_companies', 'group', 'Companies & Contacts', NULL, 'bi bi-building', 200, 1, 1, 1),
(3210, 3200, 2, 'companies', 'view', 'Companies', '/companies', 'bi bi-building', 10, 1, 1, 1),
(3220, 3200, 2, 'partners', 'view', 'Partners', '/partners', 'bi bi-people', 20, 1, 1, 1),
(3225, 3200, 2, 'suppliers', 'view', 'Suppliers', '/suppliers', 'bi bi-truck', 25, 1, 1, 1),
(3230, 3200, 2, 'contacts', 'view', 'Contacts', '/contacts', 'bi bi-person-vcard', 30, 1, 1, 1),
-- 3. Marketing
(3700, 3010, 2, 'group_marketing', 'group', 'Marketing', NULL, 'bi bi-megaphone', 300, 1, 1, 1),
(3705, 3700, 2, 'campaigns', 'view', 'Campaigns', '/campaigns', 'bi bi-megaphone', 5, 1, 1, 1),
(3305, 3700, 2, 'carts', 'view', 'Carts', '/carts', 'bi bi-cart3', 10, 1, 1, 1),
(3308, 3700, 2, 'inquiries', 'view', 'Inquiries', '/inquiries', 'bi bi-chat-square-text', 20, 1, 1, 1),
(3720, 3700, 2, 'reviews', 'view', 'Product Reviews', '/reviews', 'bi bi-star-half', 25, 1, 1, 1),
-- 4. Sales (Sprzedaz)
(3300, 3010, 2, 'group_sales', 'group', 'Sales', NULL, 'bi bi-briefcase', 400, 1, 1, 1),
(3310, 3300, 2, 'opportunities', 'view', 'Opportunities', '/opportunities', 'bi bi-bullseye', 10, 1, 1, 1),
(3320, 3300, 2, 'quotes', 'view', 'Quotes', '/quotes', 'bi bi-file-earmark-text', 20, 1, 1, 1),
(3330, 3300, 2, 'orders', 'view', 'Orders', '/orders', 'bi bi-bag-check', 30, 1, 1, 1),
(3340, 3300, 2, 'process_targets', 'view', 'Sales Targets',
     '/process-targets', 'bi bi-flag-fill', 40, 1, 1, 1),
-- 5. Execution (Realizacja)
(3400, 3010, 2, 'group_delivery', 'group', 'Execution', NULL, 'bi bi-kanban', 500, 1, 1, 1),
(3410, 3400, 2, 'projects', 'view', 'Projects', '/projects', 'bi bi-kanban', 10, 1, 1, 1),
(3420, 3400, 2, 'project_stages', 'view', 'Project Stages',
     '/project-stages', 'bi bi-diagram-2', 20, 1, 1, 1),
(3430, 3400, 2, 'project_tasks', 'view', 'Tasks',
     '/project-tasks', 'bi bi-check2-square', 30, 1, 1, 1),
-- 6. Support (Wsparcie)
(3500, 3010, 2, 'group_support', 'group', 'Support', NULL, 'bi bi-life-preserver', 600, 1, 1, 1),
(3510, 3500, 2, 'tickets', 'view', 'Tickets', '/tickets', 'bi bi-ticket-detailed', 10, 1, 1, 1),
(3520, 3500, 2, 'contracts', 'view', 'Contracts',
     '/contracts', 'bi bi-file-earmark-check', 20, 1, 1, 1),
(3530, 3500, 2, 'knowledge_base', 'view', 'Knowledge Base',
     '/knowledge-base', 'bi bi-journal-bookmark', 30, 1, 1, 1),
-- 7. Accounting (Ksiegowosc)
(3550, 3010, 2, 'group_accounting', 'group', 'Accounting', NULL, 'bi bi-calculator', 700, 1, 1, 1),
(3335, 3550, 2, 'invoices', 'view', 'Invoices', '/invoices', 'bi bi-receipt-cutoff', 10, 1, 1, 1),
(3336, 3550, 2, 'proforma_invoices', 'view', 'Proforma Invoices',
     '/proforma-invoices', 'bi bi-file-earmark-ruled', 15, 1, 1, 1),
(3338, 3550, 2, 'cost_invoices', 'view', 'Purchase Invoices',
     '/cost-invoices', 'bi bi-file-earmark-arrow-down', 20, 1, 1, 1),
(3342, 3550, 2, 'invoice_payments', 'view', 'Payments & Settlements',
     '/invoice-payments', 'bi bi-cash-coin', 25, 1, 1, 1),
(3345, 3550, 2, 'bank_accounts', 'view', 'Bank Accounts',
     '/bank-accounts', 'bi bi-bank2', 30, 1, 1, 1),
-- 8. Products & Services (Produkty i uslugi)
(3600, 3010, 2, 'group_catalog', 'group', 'Products & Services', NULL, 'bi bi-box-seam', 800, 1, 1, 1),
(3610, 3600, 2, 'products', 'view', 'Products', '/products', 'bi bi-box-seam', 10, 1, 1, 1),
(3620, 3600, 2, 'services', 'view', 'Services', '/services', 'bi bi-tools', 20, 1, 1, 1),
(3622, 3600, 2, 'digitals', 'view', 'Digitals', '/digitals', 'bi bi-cloud-check', 22, 1, 1, 1),
(3625, 3600, 2, 'categories', 'view', 'Categories', '/categories', 'bi bi-diagram-3', 25, 1, 1, 1),
(3630, 3600, 2, 'sold_items', 'view', 'Sold Items',
     '/sold-items', 'bi bi-box-arrow-up-right', 30, 1, 1, 1),
-- 8B. Logistics (Logistyka)
(3850, 3010, 2, 'group_logistics', 'group', 'Logistics', NULL, 'bi bi-boxes', 850, 1, 1, 1),
(3851, 3850, 2, 'warehouses', 'view', 'Warehouses', '/warehouses', 'bi bi-boxes', 10, 1, 1, 1),
(3859, 3850, 2, 'purchase_orders', 'view', 'Purchase Orders',
     '/logistics/purchase-orders', 'bi bi-bag-plus', 15, 1, 1, 1),
(3852, 3850, 2, 'goods_receipts', 'view', 'Goods Receipts',
     '/logistics/pz', 'bi bi-box-arrow-in-down', 20, 1, 1, 1),
(3853, 3850, 2, 'goods_issues', 'view', 'Goods Issues',
     '/logistics/wz', 'bi bi-box-arrow-up', 30, 1, 1, 1),
(3854, 3850, 2, 'internal_receipts', 'view', 'Internal Receipts',
     '/logistics/pw', 'bi bi-box-arrow-in-right', 40, 1, 1, 1),
(3855, 3850, 2, 'internal_issues', 'view', 'Internal Issues',
     '/logistics/rw', 'bi bi-box-arrow-left', 50, 1, 1, 1),
(3856, 3850, 2, 'warehouse_returns', 'view', 'Warehouse Returns',
     '/logistics/zw', 'bi bi-arrow-return-left', 60, 1, 1, 1),
(3857, 3850, 2, 'warehouse_transfers_out', 'view', 'Transfer Issues',
     '/logistics/mw', 'bi bi-arrow-up-right-square', 70, 1, 1, 1),
(3858, 3850, 2, 'warehouse_transfers_in', 'view', 'Transfer Receipts',
     '/logistics/mp', 'bi bi-arrow-down-left-square', 80, 1, 1, 1),
-- 9. Tools (Narzedzia)
(3900, 3010, 2, 'group_tools', 'group', 'Tools', NULL, 'bi bi-tools', 900, 1, 1, 1),
(3160, 3900, 2, 'maps', 'view', 'Map', '/maps', 'bi bi-geo-alt', 10, 1, 1, 1),
(3170, 3900, 2, 'notifications', 'view', 'Notifications', '/notifications', 'bi bi-bell', 20, 1, 1, 1),
(3175, 3900, 2, 'user_mailboxes', 'view', 'Mailboxes', '/mailboxes', 'bi bi-inboxes', 30, 1, 1, 1),
(3190, 3900, 2, 'forms', 'view', 'Forms', '/forms', 'bi bi-ui-checks-grid', 35, 1, 1, 1),
(3180, 3900, 2, 'comments', 'view', 'Comments', '/comments', 'bi bi-chat-left-text', 40, 1, 1, 1),
(3185, 3900, 2, 'emails', 'view', 'Emails', '/emails', 'bi bi-envelope-at', 50, 1, 1, 1),
(3150, 3900, 2, 'webmail', 'view', 'Mail', '/mail', 'bi bi-inboxes', 60, 1, 1, 1)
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

DELETE FROM `t2_core_menu_records`
WHERE `id` IN (3155, 3315, 3339, 3710, 3800, 3820, 3825)
   OR `module_name` IN (
       'group_shop', 'group_inventory', 'cms_products', 'cms_categories',
       'mail_reputation', 'mail_reputation_events', 'ksef_sync_logs', 'newsletter', 'users'
   )
   OR (`id` < 10000 AND (
       (`module_name` = 'user_mailboxes' AND `id` != 3175)
       OR (`module_name` = 'comments' AND `id` != 3180)
       OR (`module_name` = 'emails' AND `id` != 3185)
       OR (
           `type` = 'group'
           AND `module_name` IN ('group_crm', 'group_virtual_desk', 'group_mail')
           AND `id` != 3100
           AND `id` NOT IN (
               SELECT `pid` FROM (
                   SELECT `parent_id` AS `pid` FROM `t2_core_menu_records` WHERE `parent_id` IS NOT NULL
               ) AS `ch`
           )
       )
   ));

UPDATE `t2_core_menu_records`
SET `target_type` = 'module_workspace', `view_access` = 'authenticated'
WHERE `id` BETWEEN 3000 AND 3999 AND `type` = 'view' AND `target_type` = 'module_view';

UPDATE `t2_core_menu_records`
SET `is_home` = 1, `target_type` = 'module_workspace', `template_id` = 5
WHERE `id` = 3110
  AND NOT EXISTS (
      SELECT 1 FROM (SELECT `id` FROM `t2_core_menu_records` WHERE `is_home` = 1 AND `id` != 3110) AS `existing_home`
  );
