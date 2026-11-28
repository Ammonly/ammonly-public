-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Products - Picklists (Modules 90, 91)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(95, 90, 'product_status', 'Product Status',
 'Product lifecycle and sales status', 1, 1, 1, 1),
(96, 90, 'product_category', 'Product Category',
 'Product category taxonomy', 1, 1, 1, 1),
(97, 90, 'product_manufacturers', 'Manufacturer',
 'Manufacturers and brands dictionary', 1, 1, 1, 1),
(98, 91, 'service_status', 'Service Status',
 'Service lifecycle and sales status', 1, 1, 1, 1),
(99, 91, 'service_category', 'Service Category',
 'Offered services taxonomy', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 95: product_status
(410, 95, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-check', 1, 1, 1, 1),
(411, 95, 'in_sale', 'In Sale', 20, 'success', 'bi bi-cart-check', 0, 1, 1, 1),
(412, 95, 'suspended', 'Suspended', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(413, 95, 'ended', 'Completed', 40, 'secondary', 'bi bi-check2-all', 0, 1, 1, 1),

-- Picklist 96: product_category
(420, 96, 'it_hardware', 'Hardware IT', 10, 'primary', 'bi bi-laptop', 1, 1, 1, 1),
(421, 96, 'software', 'Software', 20, 'azure', 'bi bi-code-slash', 0, 1, 1, 1),
(422, 96, 'networking', 'Networks & Servers', 30, 'teal', 'bi bi-router', 0, 1, 1, 1),
(423, 96, 'accessories', 'Accessories', 40, 'info', 'bi bi-headphones', 0, 1, 1, 1),
(424, 96, 'other', 'Other', 50, 'secondary', 'bi bi-box', 0, 1, 1, 1),

-- Picklist 97: product_manufacturers
(430, 97, 'dell', 'Dell', 10, 'primary', 'bi bi-building', 0, 1, 1, 1),
(431, 97, 'hp', 'HP', 20, 'info', 'bi bi-building', 0, 1, 1, 1),
(432, 97, 'lenovo', 'Lenovo', 30, 'danger', 'bi bi-building', 0, 1, 1, 1),
(433, 97, 'apple', 'Apple', 40, 'dark', 'bi bi-apple', 0, 1, 1, 1),
(434, 97, 'cisco', 'Cisco', 50, 'azure', 'bi bi-hdd-network', 0, 1, 1, 1),
(435, 97, 'microsoft', 'Microsoft', 60, 'warning', 'bi bi-microsoft', 0, 1, 1, 1),
(436, 97, 'other', 'Other', 70, 'secondary', 'bi bi-tag', 1, 1, 1, 1),

-- Picklist 98: service_status
(440, 98, 'planned', 'Planned', 10, 'info', 'bi bi-calendar-check', 1, 1, 1, 1),
(441, 98, 'in_sale', 'In Sale', 20, 'success', 'bi bi-cart-check', 0, 1, 1, 1),
(442, 98, 'suspended', 'Suspended', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(443, 98, 'ended', 'Completed', 40, 'secondary', 'bi bi-check2-all', 0, 1, 1, 1),

-- Picklist 99: service_category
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
