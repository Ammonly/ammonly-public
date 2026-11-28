-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Helpdesk Users - Default DataGrid Filters (Module 98)
-- ============================================================================

INSERT INTO `p_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`, `default_order`,
 `per_page`, `is_default`, `is_system`, `scope`, `conditions`, `co_owners`, `created_by`, `owner`)
VALUES
(98, 'all', 'All', 'bi bi-people-fill text-primary',
 CONCAT('["first_name","last_name","username","role","profile_id",',
        '"access_id","is_superuser","status","email"]'),
 'username', 'ASC', 15, 1, 1, 'public', NULL, NULL, 1, 1),

(98, 'active', 'Active', 'bi bi-person-fill-check text-success',
 CONCAT('["first_name","last_name","username","role","profile_id",',
        '"access_id","is_superuser","status","email"]'),
 'username', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"=","value":"active"}]', NULL, 1, 1),

(98, 'inactive', 'Inactive', 'bi bi-person-fill-dash text-secondary',
 CONCAT('["first_name","last_name","username","role","profile_id",',
        '"access_id","is_superuser","status","email"]'),
 'username', 'ASC', 15, 0, 1, 'public',
 '[{"field":"status","operator":"=","value":"inactive"}]', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`          = VALUES(`label`),
    `icon_class`     = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`),
    `conditions`     = VALUES(`conditions`),
    `scope`          = VALUES(`scope`),
    `is_default`     = VALUES(`is_default`);
