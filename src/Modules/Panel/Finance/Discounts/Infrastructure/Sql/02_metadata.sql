-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Discount - Discounts Metadata
-- ============================================================================
-- Update: 21_discount_module_seed.sql
-- Description: Standard default discounts, module definition and menu entries
-- ============================================================================

INSERT INTO `t2_mod_discounts_records` (
    `discount_code`, `discount_name`, `discount_type`, `discount_value`,
    `is_default`, `is_active`, `special_access`, `created_by`, `owner`
) VALUES
    ('RABAT_0', 'No Discount', 'percent', 0.00000, 1, 1, 1, 1, 1),
    ('RABAT_5', 'Standard 5% Discount', 'percent', 5.00000, 0, 1, 1, 1, 1),
    ('RABAT_10', 'Loyal Customer 10% Discount', 'percent', 10.00000, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE 
    `discount_name` = VALUES(`discount_name`),
    `discount_type` = VALUES(`discount_type`),
    `discount_value` = VALUES(`discount_value`);

-- Module Registration
INSERT INTO `t1_core_module_records` (
    `id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`,
    `api_endpoint`, `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`,
    `description`, `table_name`, `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`
) VALUES (
    89, 'dynamic', 'discounts', 1, 'panel', 'platform.discounts', 1, 'Discounts & Offers',
    '/settings/discounts', '/htmx/discount/list', 'bi bi-percent', '1.0.0', 1, 1, 1, 'list',
    'Discount rates and deduction rules catalog',
    't1_mod_discounts_records', 'disc', 'id', '[1]', 1, 1
) ON DUPLICATE KEY UPDATE
    `type` = VALUES(`type`),
    `label` = VALUES(`label`),
    `route_url` = VALUES(`route_url`),
    `has_list` = VALUES(`has_list`),
    `has_grid` = VALUES(`has_grid`),
    `table_name` = VALUES(`table_name`),
    `allowed_hosts` = VALUES(`allowed_hosts`),
    `tier` = VALUES(`tier`),
    `tier_id` = VALUES(`tier_id`),
    `is_panel_managed` = VALUES(`is_panel_managed`),
    `is_active` = 1;

-- Seed Profile Permissions for Administrator
INSERT INTO `t1_core_profile_modules` (
    `profile_id`, `module_name`, `can_view`, `can_create`, `can_edit`, `can_delete`
) VALUES (
    1, 'discounts', 1, 1, 1, 1
) ON DUPLICATE KEY UPDATE
    `can_view` = 1, `can_create` = 1, `can_edit` = 1, `can_delete` = 1;
