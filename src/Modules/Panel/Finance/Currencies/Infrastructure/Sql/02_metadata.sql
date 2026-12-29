-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Currencies - Metadata & Navigation
-- ============================================================================

-- 1. Register Module in t1_core_module_records
INSERT INTO `t1_core_module_records` (
    `id`, `type`, `name`, `tier_id`, `tier`, `system_key`, `is_panel_managed`, `label`, `route_url`,
    `api_endpoint`, `icon_class`, `version`, `is_active`, `has_list`, `has_grid`, `default_view`,
    `description`, `table_name`, `table_alias`, `primary_key`, `allowed_hosts`, `created_by`, `owner`
)
VALUES (
    87, 'dynamic', 'currencies', 1, 'panel', 'platform.currencies', 1, 'Currencies',
    '/settings/currencies', '/api/v1/currencies', 'bi bi-currency-exchange', '1.0.0', 1, 1, 1, 'list',
    'Currencies and exchange rates catalog', 't1_mod_currencies_records', 'curr', 'id', '[1]', 1, 1
)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `route_url` = VALUES(`route_url`),
    `icon_class` = VALUES(`icon_class`),
    `table_name` = VALUES(`table_name`),
    `table_alias` = VALUES(`table_alias`),
    `tier` = VALUES(`tier`),
    `tier_id` = VALUES(`tier_id`),
    `is_panel_managed` = VALUES(`is_panel_managed`),
    `allowed_hosts` = VALUES(`allowed_hosts`);

-- 2. Register / Update Picklist Definition
INSERT INTO `t1_core_picklist_records` (
    `id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `special_access`,
    `created_by`, `owner`
)
SELECT 75, m.id, 'currency', 'Currency', 'Billing Currency', 1, 1, 1, 1, 1
FROM `t1_core_module_records` m
WHERE m.name = 'currencies'
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `is_active` = VALUES(`is_active`),
    `is_system` = VALUES(`is_system`);
