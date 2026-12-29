-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/SoldItems - Picklists (Module 92: Sold Items)
-- ============================================================================

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(100, 92, 'sold_item_status', 'Sold Item Status',
 'Sold item lifecycle and delivery status', 1, 1, 1, 1),
(212, 92, 'sold_item_type', 'Sold Item Type',
 'Catalog category of the sold item (Product, Service, Digital)', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `module_id` = VALUES(`module_id`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 100: sold_item_status
(460, 100, 'active', 'Active', 10, 'success', 'bi bi-check-circle', 1, 1, 1, 1),
(461, 100, 'terminated', 'Completed', 20, 'secondary', 'bi bi-x-circle', 0, 1, 1, 1),
(462, 100, 'suspended', 'Suspended', 30, 'warning', 'bi bi-pause-circle', 0, 1, 1, 1),
(463, 100, 'complaint', 'Under Claim', 40, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1),
(464, 100, 'returned', 'Returned', 50, 'dark', 'bi bi-arrow-return-left', 0, 1, 1, 1),
(465, 100, 'cancelled', 'Cancelled', 60, 'secondary', 'bi bi-slash-circle', 0, 1, 1, 1),
(466, 100, 'expired', 'Expired', 70, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),

-- Picklist 212: sold_item_type
(9720, 212, 'product', 'Product', 10, 'primary', 'bi bi-box-seam', 1, 1, 1, 1),
(9721, 212, 'service', 'Service', 20, 'teal', 'bi bi-tools', 0, 1, 1, 1),
(9722, 212, 'digital', 'Digital', 30, 'cyan', 'bi bi-cloud-check', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);
