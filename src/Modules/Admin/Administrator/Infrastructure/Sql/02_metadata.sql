-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Admin/Administrator - Metadata & Field Definitions
-- ============================================================================
-- Required Baseline Data: Field Definitions for Module 97 (system_administrators)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(410, 97, 'basic', 'Basic Information', 'bi bi-info-circle', 10, 1, 1, 1, 1, 1),
(411, 97, 'interface', 'Interface', 'bi bi-window-desktop', 15, 0, 1, 1, 1, 1),
(412, 97, 'system', 'System Information', 'bi bi-gear', 20, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`), `label` = VALUES(`label`), `is_active` = 1;

INSERT INTO `p_core_field_records`
(`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`,
 `is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`,
 `is_readonly`, `sort_order`, `section_id`, `picklist_id`, `relation_module`,
 `relation_table`, `relation_key`, `relation_label`, `relation_display`,
 `validation_rules`, `filter_options`, `default_value`, `placeholder`,
 `special_access`, `created_by`, `owner`)
VALUES
-- Section 410: Basic Information
-- Field order: First Name, Last Name, Initials, Login, Superior, Superuser, Status, Phone, Email
(97, 'first_name', 'admu.first_name', 'First Name', 1001,
 1, 1, 0, 0, 0, 0, 10, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'last_name', 'admu.last_name', 'Last Name', 1001,
 1, 1, 0, 0, 0, 0, 20, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'initials', 'admu.initials', 'Initials', 1001,
 1, 1, 0, 0, 0, 0, 30, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'username', 'admu.username', 'Username', 1001,
 1, 1, 1, 1, 0, 0, 40, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'parent_id', 'admu.parent_id', 'Superior', 7001,
 1, 1, 0, 0, 0, 0, 50, 410, NULL, 'users',
 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(97, 'is_superuser', 'admu.is_superuser', 'Superuser', 5004,
 1, 1, 0, 0, 0, 0, 60, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'status', 'admu.status', 'Status', 6001,
 1, 1, 1, 0, 0, 0, 70, 410, 2, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'active', NULL, 1, 1, 1),
(97, 'phone', 'admu.phone', 'Phone', 1006,
 1, 1, 0, 0, 0, 0, 80, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'email', 'admu.email', 'Email', 1003,
 1, 1, 1, 1, 0, 0, 90, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'avatar_url', 'admu.avatar_url', 'Avatar / Image', 6012,
 0, 0, 0, 1, 0, 0, 100, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'color', 'admu.color', 'Color', 6005,
 1, 1, 0, 0, 0, 0, 110, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'primary', NULL, 1, 1, 1),
(97, 'password_hash', 'admu.password_hash', 'Password', 1008,
 0, 0, 1, 0, 0, 0, 120, 410, NULL, NULL, NULL, NULL, NULL, NULL,
 '{"is_visible_detail":false}', NULL, NULL, NULL, 1, 1, 1),

-- Section 411: Interface Configuration
(97, 'locale', 'admu.locale', 'Language', 6001,
 1, 1, 0, 0, 0, 0, 10, 411, 8, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'pl', NULL, 1, 1, 1),
(97, 'timezone', 'admu.timezone', 'Timezone', 6006,
 1, 1, 0, 0, 0, 0, 20, 411, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, 'Europe/Warsaw', NULL, 1, 1, 1),
(97, 'working_hours_start', 'admu.working_hours_start', 'Working Hours (From)', 1001,
 1, 1, 0, 0, 0, 0, 30, 411, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '08:00', NULL, 1, 1, 1),
(97, 'working_hours_end', 'admu.working_hours_end', 'Working Hours (To)', 1001,
 1, 1, 0, 0, 0, 0, 40, 411, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '16:00', NULL, 1, 1, 1),
(97, 'default_meeting_duration', 'admu.default_meeting_duration', 'Default Meeting Duration', 6001,
 1, 1, 0, 0, 0, 0, 50, 411, 90, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '30', NULL, 1, 1, 1),
(97, 'default_time_precision', 'admu.default_time_precision', 'Default Time Precision', 6001,
 1, 1, 0, 0, 0, 0, 60, 411, 91, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '5', NULL, 1, 1, 1),

-- Section 412: System Configuration
-- Created By before Owner, ID at the very end
(97, 'created_by', 'admu.created_by', 'Created By', 7004,
 1, 1, 0, 0, 1, 1, 910, 412, NULL, 'users',
 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(97, 'owner', 'admu.owner', 'Owner', 7004,
 1, 1, 0, 0, 0, 0, 920, 412, NULL, 'users',
 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(97, 'co_owners', 'admu.co_owners', 'Co-owners', 7005,
 0, 1, 0, 0, 0, 0, 930, 412, NULL, 'users',
 'p_mod_users_records', 'id', 'username', NULL, NULL, NULL,
 NULL, NULL, 1, 1, 1),
(97, 'created_at', 'admu.created_at', 'Created At', 4002,
 1, 1, 0, 0, 1, 1, 940, 412, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'updated_at', 'admu.updated_at', 'Updated At', 4002,
 1, 1, 1, 0, 1, 1, 950, 412, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1),
(97, 'special_access', 'admu.special_access', 'Access', 6010,
 1, 1, 0, 0, 1, 1, 960, 412, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, '1', NULL, 1, 1, 1),
(97, 'id', 'admu.id', 'ID', 2001,
 1, 1, 0, 0, 1, 1, 990, 412, NULL, NULL, NULL, NULL, NULL, NULL,
 NULL, NULL, NULL, NULL, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`           = VALUES(`label`),
    `section_id`      = VALUES(`section_id`),
    `uitype_id`       = VALUES(`uitype_id`),
    `sort_order`      = VALUES(`sort_order`),
    `relation_module` = VALUES(`relation_module`),
    `relation_table`  = VALUES(`relation_table`),
    `relation_key`    = VALUES(`relation_key`),
    `relation_label`  = VALUES(`relation_label`);
