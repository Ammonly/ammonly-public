-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/User - Default Filters (Module 16)
-- ============================================================================

INSERT INTO `t1_core_filter_records`
(`module_id`, `name`, `label`, `icon_class`, `visible_fields`, `default_sort`,
 `default_order`, `per_page`, `is_default`, `is_system`, `scope`, `conditions`,
 `created_by`, `owner`)
VALUES
(16, 'all', 'All Users', 'bi bi-people-fill',
 CONCAT('["first_name","last_name","username","job_title","profile_id",',
        '"access_id","is_superuser","status","email"]'),
 'username', 'ASC', 15, 1, 1, 'public', NULL, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `visible_fields` = VALUES(`visible_fields`);
