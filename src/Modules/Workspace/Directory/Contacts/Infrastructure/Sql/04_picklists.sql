-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Contacts - Picklists (Module 38)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(50, 38, 'gender', 'Gender', 'Contact gender selection dictionary', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(150, 50, 'female', 'Female', 10, 'purple', 'bi bi-gender-female', 0, 1, 1, 1),
(151, 50, 'male', 'Male', 20, 'azure', 'bi bi-gender-male', 0, 1, 1, 1),
(152, 50, 'other', 'Other / Unspecified', 30, 'secondary', 'bi bi-gender-ambiguous', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
