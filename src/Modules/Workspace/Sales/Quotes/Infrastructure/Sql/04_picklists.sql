-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(102, 66, 'quote_stage', 'Quote Stage',
 'Sales quote negotiation and approval lifecycle stage', 1, 1, 1, 1),
(103, 66, 'quote_category', 'Quote / Order Category',
 'Commercial line items categorization taxonomy', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `locks_record_edit`, `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(475, 102, 'draft', 'Draft', 10, 'secondary', 'bi bi-pencil', 0, 1, 1, 1, 1),
(476, 102, 'sent', 'Sent', 20, 'info', 'bi bi-send', 0, 0, 1, 1, 1),
(477, 102, 'accepted', 'Accepted', 30, 'success', 'bi bi-check-circle', 0, 0, 1, 1, 1),
(10206, 102, 'ordered', 'Ordered', 35, 'primary', 'bi bi-bag-check', 1, 0, 1, 1, 1),
(478, 102, 'rejected', 'Rejected', 40, 'danger', 'bi bi-x-circle', 0, 0, 1, 1, 1),
(479, 102, 'cancelled', 'Cancelled', 50, 'dark', 'bi bi-slash-circle', 0, 0, 1, 1, 1),
(480, 103, 'services', 'Services', 10, 'primary', 'bi bi-tools', 0, 1, 1, 1, 1),
(481, 103, 'products', 'Products', 20, 'success', 'bi bi-box', 0, 0, 1, 1, 1),
(482, 103, 'mixed', 'Mixed', 30, 'azure', 'bi bi-collection', 0, 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `locks_record_edit` = VALUES(`locks_record_edit`),
    `is_default` = VALUES(`is_default`);
