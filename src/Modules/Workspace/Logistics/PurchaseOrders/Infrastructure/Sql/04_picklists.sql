-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(423, 158, 'purchase_order_status', 'Purchase Order Status',
 'Supplier purchase order lifecycle workflow from draft through supplier confirmation and warehouse delivery',
 1, 1, 1, 1),
(424, 158, 'cost_settlement_status', 'Cost Settlement Status',
 'Cost invoice to order financial cost allocation status', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`       = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_system`   = VALUES(`is_system`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `stage_category`, `locks_record_edit`, `is_lock_irreversible`, `unlock_action`,
 `lock_exempt_fields_json`, `is_default`, `is_editable`, `is_active`, `created_by`, `owner`)
VALUES
(42301, 423, 'draft', 'DRF', 'Draft', 10, 'secondary', 'bi bi-pencil',
 'open', 0, 0, NULL, NULL, 1, 0, 1, 1, 1),
(42302, 423, 'sent', 'SNT', 'Sent to Supplier', 20, 'info', 'bi bi-send',
 'open', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42303, 423, 'confirmed', 'CNF', 'Confirmed', 30, 'primary', 'bi bi-check2-square',
 'open', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42304, 423, 'partially_received', 'PRT', 'Partially Received', 40, 'warning', 'bi bi-box-arrow-in-down',
 'open', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42305, 423, 'received', 'RCV', 'Received', 50, 'success', 'bi bi-check-circle-fill',
 'won', 1, 0, 'edit',
 '["notes","settled_cost_net","remaining_cost_net","cost_settlement_status","is_shared","owner","co_owners"]',
 0, 0, 1, 1, 1),
(42306, 423, 'cancelled', 'CAN', 'Cancelled', 60, 'danger', 'bi bi-x-circle',
 'cancelled', 1, 1, NULL, NULL, 0, 0, 1, 1, 1),

(42401, 424, 'unsettled', 'UNS', 'Unsettled', 10, 'secondary', 'bi bi-circle',
 'open', 0, 0, NULL, NULL, 1, 0, 1, 1, 1),
(42402, 424, 'partially_settled', 'PRT', 'Partially Settled', 20, 'warning', 'bi bi-pie-chart',
 'open', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42403, 424, 'settled', 'STL', 'Settled', 30, 'success', 'bi bi-check-circle-fill',
 'won', 0, 0, NULL, NULL, 0, 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `short_code`              = VALUES(`short_code`),
    `label`                   = VALUES(`label`),
    `sort_order`              = VALUES(`sort_order`),
    `color`                   = VALUES(`color`),
    `icon_class`              = VALUES(`icon_class`),
    `stage_category`          = VALUES(`stage_category`),
    `locks_record_edit`       = VALUES(`locks_record_edit`),
    `is_lock_irreversible`    = VALUES(`is_lock_irreversible`),
    `unlock_action`           = VALUES(`unlock_action`),
    `lock_exempt_fields_json` = VALUES(`lock_exempt_fields_json`),
    `is_default`              = VALUES(`is_default`),
    `is_editable`             = VALUES(`is_editable`);
