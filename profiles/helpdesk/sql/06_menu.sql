-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Profile Menu: helpdesk (Target Tier 2: Helpdesk Navigation Hierarchy)
-- ============================================================================

INSERT INTO `h_core_menu_records` (
    `id`, `parent_id`, `target_tier_id`, `module_name`, `type`, `label`, `route_url`,
    `icon_class`, `sort_order`, `is_active`, `created_by`, `owner`
) VALUES
    -- 0. Helpdesk Root Header
    (2010, NULL, 2, 'root_helpdesk', 'header', 'Menu', NULL, 'bi bi-menu-button-wide', 10, 1, 1, 1),

    -- 1. Virtual Desk (Dashboard, Documents, Notifications)
    (2100, 2010, 2, 'group_desktop', 'group', 'Virtual Desk', NULL, 'bi bi-grid-1x2', 100, 1, 1, 1),
    (2110, 2100, 2, 'dashboard', 'view', 'Dashboard', '/dashboard', 'bi bi-speedometer2', 10, 1, 1, 1),
    (2130, 2100, 2, 'documents', 'view', 'Documents', '/documents', 'bi bi-file-earmark-text', 30, 1, 1, 1),
    (2140, 2100, 2, 'notifications', 'view', 'Notifications', '/notifications', 'bi bi-bell', 40, 1, 1, 1),

    -- 2. Customers (Companies & Shared Billing)
    (2200, 2010, 2, 'group_clients', 'group', 'Customers', NULL, 'bi bi-building', 200, 1, 1, 1),
    (2210, 2200, 2, 'companies', 'view', 'Companies', '/companies', 'bi bi-building', 10, 1, 1, 1),
    (2220, 2200, 2, 'invoices', 'view', 'Invoices', '/invoices', 'bi bi-receipt-cutoff', 20, 1, 1, 1),

    -- 3. Support & Tickets (Tickets, Contracts, Sold Items, Knowledge Base, Comments, Work Time)
    (2300, 2010, 2, 'group_support', 'group', 'Support', NULL, 'bi bi-headset', 300, 1, 1, 1),
    (2310, 2300, 2, 'tickets', 'view', 'Tickets', '/tickets', 'bi bi-ticket-detailed', 10, 1, 1, 1),
    (2320, 2300, 2, 'contracts', 'view', 'Contracts', '/contracts', 'bi bi-file-earmark-check', 20, 1, 1, 1),
    (2325, 2300, 2, 'sold_items', 'view', 'Sold Items', '/sold-items', 'bi bi-box-arrow-up-right', 25, 1, 1, 1),
    (2328, 2300, 2, 'knowledge_base', 'view', 'Knowledge Base',
     '/knowledge-base', 'bi bi-journal-bookmark', 28, 1, 1, 1),
    (2330, 2300, 2, 'comments', 'view', 'Comments', '/comments', 'bi bi-chat-left-text', 30, 1, 1, 1),
    (2340, 2300, 2, 'work_time', 'view', 'Work Time', '/work-time', 'bi bi-stopwatch', 40, 1, 1, 1),
    (2350, 2300, 2, 'process_targets', 'view', 'Process Targets', '/process-targets', 'bi bi-bullseye', 50, 1, 1, 1)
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

UPDATE `h_core_menu_records`
SET `target_type` = 'module_workspace', `view_access` = 'authenticated'
WHERE `id` BETWEEN 2000 AND 2999 AND `type` = 'view' AND `target_type` = 'module_view';

UPDATE `h_core_menu_records`
SET `is_home` = 1, `target_type` = 'module_workspace', `template_id` = 5
WHERE `id` = 2110
  AND NOT EXISTS (
      SELECT 1 FROM (SELECT `id` FROM `h_core_menu_records` WHERE `is_home` = 1 AND `id` != 2110) AS `existing_home`
  );
