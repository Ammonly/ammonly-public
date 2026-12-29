-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(98, 91, 'service_status', 'Service Status',
 'Service lifecycle and sales status', 1, 1, 1, 1),
(99, 91, 'service_category', 'Service Category',
 'Offered services taxonomy', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(440, 98, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-check', 1, 1, 1, 1),
(441, 98, 'in_sale', 'In Sale', 20, 'success', 'bi bi-cart-check', 0, 1, 1, 1),
(442, 98, 'suspended', 'Suspended', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(443, 98, 'ended', 'Completed', 40, 'secondary', 'bi bi-check2-all', 0, 1, 1, 1),
(450, 99, 'implementation', 'Deployments', 10, 'primary', 'bi bi-gear-fill', 1, 1, 1, 1),
(451, 99, 'support_maintenance', 'Support & Service', 20, 'success', 'bi bi-tools', 0, 1, 1, 1),
(452, 99, 'consulting', 'Consulting & Audits', 30, 'azure', 'bi bi-chat-square-text', 0, 1, 1, 1),
(453, 99, 'cloud_hosting', 'Cloud Services', 40, 'teal', 'bi bi-cloud', 0, 1, 1, 1),
(454, 99, 'training', 'Training', 50, 'warning', 'bi bi-mortarboard', 0, 1, 1, 1),
(455, 99, 'other', 'Other', 60, 'secondary', 'bi bi-briefcase', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
