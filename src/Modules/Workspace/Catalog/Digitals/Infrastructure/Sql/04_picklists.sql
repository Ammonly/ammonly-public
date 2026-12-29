-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Digitals - Picklists (Module 99: Digitals)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(210, 99, 'digital_status', 'Digital Status',
 'Digital item lifecycle and sales status', 1, 1, 1, 1),
(211, 99, 'digital_category', 'Digital Category',
 'Digital item category taxonomy (License, Subscription, SaaS, E-book, Voucher)', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 210: digital_status
(9701, 210, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-check', 1, 1, 1, 1),
(9702, 210, 'in_sale', 'In Sale', 20, 'success', 'bi bi-cart-check', 0, 1, 1, 1),
(9703, 210, 'suspended', 'Suspended', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(9704, 210, 'ended', 'Completed', 40, 'secondary', 'bi bi-check2-all', 0, 1, 1, 1),

-- Picklist 211: digital_category
(9710, 211, 'license', 'License', 10, 'primary', 'bi bi-key', 1, 1, 1, 1),
(9711, 211, 'subscription', 'Subscription', 20, 'success', 'bi bi-arrow-repeat', 0, 1, 1, 1),
(9712, 211, 'saas', 'SaaS / Cloud', 30, 'cyan', 'bi bi-cloud-check', 0, 1, 1, 1),
(9713, 211, 'ebook_file', 'E-book / Digital File', 40, 'indigo', 'bi bi-file-earmark-arrow-down', 0, 1, 1, 1),
(9714, 211, 'voucher', 'Voucher / Code', 50, 'pink', 'bi bi-ticket-perforated', 0, 1, 1, 1),
(9715, 211, 'course', 'Course / Training', 60, 'warning', 'bi bi-mortarboard', 0, 1, 1, 1),
(9716, 211, 'support_pack', 'Support Pack', 70, 'teal', 'bi bi-shield-check', 0, 1, 1, 1),
(9717, 211, 'other', 'Other', 80, 'secondary', 'bi bi-box', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
