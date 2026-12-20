-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: User/Quotes - Picklists (Modules 66: Quotes & 69: Orders)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`,
 `created_by`, `owner`)
VALUES
(102, 66, 'quote_stage', 'Quote Stage',
 'Sales quote negotiation and approval lifecycle stage', 1, 1, 1, 1),
(103, 66, 'quote_category', 'Quote / Order Category',
 'Commercial line items categorization taxonomy', 1, 1, 1, 1),
(104, 69, 'order_status', 'Order Status',
 'Order fulfillment and delivery progression status', 1, 1, 1, 1),
(245, 69, 'order_source', 'Order Source',
 'Origination channel or creation method of the order', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `locks_record_edit`, `is_default`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 102: quote_stage
(475, 102, 'draft', 'Draft', 10, 'secondary', 'bi bi-pencil', 0, 1, 1, 1, 1),
(476, 102, 'sent', 'Sent', 20, 'info', 'bi bi-send', 0, 0, 1, 1, 1),
(477, 102, 'accepted', 'Accepted', 30, 'success', 'bi bi-check-circle', 0, 0, 1, 1, 1),
(10206, 102, 'ordered', 'Ordered', 35, 'primary', 'bi bi-bag-check', 1, 0, 1, 1, 1),
(478, 102, 'rejected', 'Rejected', 40, 'danger', 'bi bi-x-circle', 0, 0, 1, 1, 1),
(479, 102, 'cancelled', 'Cancelled', 50, 'dark', 'bi bi-slash-circle', 0, 0, 1, 1, 1),

-- Picklist 103: quote_category
(480, 103, 'services', 'Services', 10, 'primary', 'bi bi-tools', 0, 1, 1, 1, 1),
(481, 103, 'products', 'Products', 20, 'success', 'bi bi-box', 0, 0, 1, 1, 1),
(482, 103, 'mixed', 'Mixed', 30, 'azure', 'bi bi-collection', 0, 0, 1, 1, 1),

-- Picklist 104: order_status
(485, 104, 'created', 'Created', 10, 'secondary', 'bi bi-plus-circle', 0, 1, 1, 1, 1),
(486, 104, 'in_progress', 'In Progress', 20, 'primary', 'bi bi-gear', 0, 0, 1, 1, 1),
(487, 104, 'shipped', 'Sent', 30, 'info', 'bi bi-truck', 0, 0, 1, 1, 1),
(488, 104, 'delivered', 'Delivered', 40, 'success', 'bi bi-check2-all', 0, 0, 1, 1, 1),
(489, 104, 'cancelled', 'Cancelled', 50, 'danger', 'bi bi-x-circle', 0, 0, 1, 1, 1),

-- Picklist 245: order_source
(24501, 245, 'manual', 'Manual CRM Entry', 10, 'secondary', 'bi bi-pencil-square', 0, 1, 1, 1, 1),
(24502, 245, 'shop_sync', 'Storefront (Sync)', 20, 'primary', 'bi bi-shop', 0, 0, 1, 1, 1),
(24503, 245, 'quote_conversion', 'Converted from Quote', 30, 'azure', 'bi bi-file-earmark-text', 0, 0, 1, 1, 1),
(24504, 245, 'cart_conversion', 'Converted from Cart', 40, 'teal', 'bi bi-cart-check', 0, 0, 1, 1, 1),
(24505, 245, 'api_import', 'API / Import', 50, 'info', 'bi bi-cloud-upload', 0, 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `locks_record_edit` = VALUES(`locks_record_edit`),
    `is_default` = VALUES(`is_default`);
