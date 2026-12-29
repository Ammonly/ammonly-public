-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(95, 90, 'product_status', 'Product Status',
 'Product lifecycle and sales status', 1, 1, 1, 1),
(96, 90, 'product_category', 'Product Category',
 'Product category taxonomy', 1, 1, 1, 1),
(97, 90, 'product_manufacturers', 'Manufacturer',
 'Manufacturers and brands dictionary', 1, 1, 1, 1),
(9001, 90, 'parcel_locker_size', 'Parcel Locker Size',
 'Parcel locker cabinet size classification', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`),
 `description` = VALUES(`description`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(410, 95, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-check', 1, 1, 1, 1),
(411, 95, 'in_sale', 'In Sale', 20, 'success', 'bi bi-cart-check', 0, 1, 1, 1),
(412, 95, 'suspended', 'Suspended', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(413, 95, 'ended', 'Completed', 40, 'secondary', 'bi bi-check2-all', 0, 1, 1, 1),
(420, 96, 'it_hardware', 'Hardware IT', 10, 'primary', 'bi bi-laptop', 1, 1, 1, 1),
(421, 96, 'software', 'Software', 20, 'azure', 'bi bi-code-slash', 0, 1, 1, 1),
(422, 96, 'networking', 'Networks & Servers', 30, 'teal', 'bi bi-router', 0, 1, 1, 1),
(423, 96, 'accessories', 'Accessories', 40, 'info', 'bi bi-headphones', 0, 1, 1, 1),
(424, 96, 'other', 'Other', 50, 'secondary', 'bi bi-box', 0, 1, 1, 1),
(430, 97, 'dell', 'Dell', 10, 'primary', 'bi bi-building', 0, 1, 1, 1),
(431, 97, 'hp', 'HP', 20, 'info', 'bi bi-building', 0, 1, 1, 1),
(432, 97, 'lenovo', 'Lenovo', 30, 'danger', 'bi bi-building', 0, 1, 1, 1),
(433, 97, 'apple', 'Apple', 40, 'dark', 'bi bi-apple', 0, 1, 1, 1),
(434, 97, 'cisco', 'Cisco', 50, 'azure', 'bi bi-hdd-network', 0, 1, 1, 1),
(435, 97, 'microsoft', 'Microsoft', 60, 'warning', 'bi bi-microsoft', 0, 1, 1, 1),
(436, 97, 'other', 'Other', 70, 'secondary', 'bi bi-tag', 1, 1, 1, 1),
(900101, 9001, 'none', 'None (Courier Only)', 10, 'secondary', 'bi bi-slash-circle', 1, 1, 1, 1),
(900102, 9001, 'A', 'Locker Size A', 20, 'success', 'bi bi-box-seam', 0, 1, 1, 1),
(900103, 9001, 'B', 'Locker Size B', 30, 'info', 'bi bi-box-seam', 0, 1, 1, 1),
(900104, 9001, 'C', 'Locker Size C', 40, 'primary', 'bi bi-box-seam', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
