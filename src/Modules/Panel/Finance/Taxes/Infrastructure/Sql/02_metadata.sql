-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Tax - Module Registration & Profile Permissions Metadata
-- ============================================================================

-- Module Registration
INSERT INTO `t1_core_module_records` (
    `id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`,
    `api_endpoint`, `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`,
    `description`, `table_name`, `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`
) VALUES (
    88, 'dynamic', 'taxes', 1, 'panel', 'platform.taxes', 1, 'Taxes & VAT', '/settings/taxes',
    '/htmx/tax/tab-rates', 'bi bi-receipt-cutoff', '1.0.0', 1, 0, 0, 'list',
    'Tax rates, multi-tax groups, determination rules and VAT settings',
    't1_mod_tax_rates_records', 'tx', 'id', '[1]', 1, 1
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
    1, 'taxes', 1, 1, 1, 1
) ON DUPLICATE KEY UPDATE
    `can_view` = 1, `can_create` = 1, `can_edit` = 1, `can_delete` = 1;
