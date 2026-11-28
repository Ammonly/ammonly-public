-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Companies - Picklists (Module 39)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(51, 39, 'company_status', 'Company Status',
 'Business relationship status with company', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(153, 51, 'lead', 'Lead', 10, 'azure', 'bi bi-star', 1, 1, 1, 1),
(154, 51, 'active', 'Active', 20, 'success', 'bi bi-check-circle', 0, 1, 1, 1),
(155, 51, 'lost', 'Lost', 30, 'danger', 'bi bi-x-circle', 0, 1, 1, 1),
(156, 51, 'inactive', 'Inactive', 40, 'secondary', 'bi bi-pause-circle', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
