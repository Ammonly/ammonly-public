-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Structure - Picklists (Module 82)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(160, 82, 'structure_type', 'Structure Type',
 'Organizational unit types dictionary', 1, 1, 1, 1),
(161, 82, 'record_active_status', 'Record Active Status',
 'Standard active/inactive status dictionary', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `color`, `sort_order`, `is_active`, `is_default`, `created_by`, `owner`)
VALUES
-- Picklist 160: structure_type
(9501, 160, 'headquarters', 'Headquarters', '#0d6efd', 10, 1, 0, 1, 1),
(9502, 160, 'branch', 'Branch', '#20c997', 20, 1, 0, 1, 1),
(9503, 160, 'affiliate', 'Subsidiary', '#6610f2', 30, 1, 0, 1, 1),
(9504, 160, 'department', 'Department', '#0dcaf0', 40, 1, 1, 1, 1),
(9505, 160, 'division', 'Division / Section', '#198754', 50, 1, 0, 1, 1),
(9506, 160, 'director', 'Directorship', '#ffc107', 60, 1, 0, 1, 1),
(9507, 160, 'manager', 'Management', '#fd7e14', 70, 1, 0, 1, 1),
(9508, 160, 'team', 'Team', '#d63384', 80, 1, 0, 1, 1),
(9509, 160, 'employee', 'Position', '#6c757d', 90, 1, 0, 1, 1),

-- Picklist 161: record_active_status
(1190, 161, 'active', 'Active', 'success', 10, 1, 1, 1, 1),
(1191, 161, 'inactive', 'Inactive', 'warning', 20, 1, 0, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `color` = VALUES(`color`),
    `sort_order` = VALUES(`sort_order`),
    `is_default` = VALUES(`is_default`);
