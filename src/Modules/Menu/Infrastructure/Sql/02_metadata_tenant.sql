-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Domain Module: Menu - Metadata (Helpdesk / Tenant Target Tier 2 Navigation)
-- ============================================================================

INSERT INTO `p_core_menu_records` (
    `id`, `parent_id`, `target_tier_id`, `module_name`, `type`, `label`, `route_url`,
    `icon_class`, `sort_order`, `is_active`, `created_by`, `owner`
) VALUES
    -- 0. Helpdesk Root Header
    (2010, NULL, 2, 'root_helpdesk', 'header', 'Menu', NULL, 'bi bi-menu-button-wide', 10, 1, 1, 1),

    -- 1. Dashboard (direct item without parent group)
    (2110, 2010, 2, 'dashboard', 'view', 'Dashboard', '/dashboard', 'bi bi-speedometer2', 10, 1, 1, 1),
    (2120, 2010, 2, 'maps', 'view', 'Map', '/maps', 'bi bi-geo-alt', 20, 1, 1, 1)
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
