-- For full copyright and license information, please see the LICENSE.md file.

INSERT INTO `t1_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(420, 150, 'warehouse_type', 'Warehouse Type',
 'Physical goods, digital license pools, service capacity, or quarantine warehouse classification', 1, 1, 1, 1),
(421, 150, 'warehouse_status', 'Warehouse Status',
 'Operational availability state of a warehouse', 1, 1, 1, 1),
(422, 150, 'warehouse_document_status', 'Warehouse Document Status',
 'Unified extensible six-stage warehouse document workflow with protected core stock-posting states', 1, 0, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_system` = VALUES(`is_system`);

INSERT INTO `t1_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`,
 `stage_category`, `locks_record_edit`, `is_lock_irreversible`, `unlock_action`,
 `lock_exempt_fields_json`, `is_default`, `is_editable`, `is_active`, `created_by`, `owner`)
VALUES
(42001, 420, 'physical', 'PHY', 'Physical Warehouse', 10, 'primary', 'bi bi-box-seam',
 'open', 0, 0, NULL, NULL, 1, 0, 1, 1, 1),
(42002, 420, 'digital', 'DIG', 'Digital & Licenses', 20, 'purple', 'bi bi-cloud-check',
 'open', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42003, 420, 'service', 'SRV', 'Service Capacity', 30, 'teal', 'bi bi-tools',
 'open', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42004, 420, 'quarantine', 'QRN', 'Quarantine / Returns', 40, 'warning', 'bi bi-shield-exclamation',
 'on_hold', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),

(42101, 421, 'active', 'ACT', 'Active', 10, 'success', 'bi bi-check-circle',
 'open', 0, 0, NULL, NULL, 1, 0, 1, 1, 1),
(42102, 421, 'inventory_freeze', 'FRZ', 'Stock-Take Freeze', 20, 'warning', 'bi bi-pause-circle',
 'on_hold', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42103, 421, 'inactive', 'INA', 'Inactive', 30, 'secondary', 'bi bi-slash-circle',
 'cancelled', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),

(42201, 422, 'draft', 'DRF', 'Draft', 10, 'secondary', 'bi bi-pencil',
 'open', 0, 0, NULL, NULL, 1, 0, 1, 1, 1),
(42202, 422, 'verification', 'VER', 'In Verification', 20, 'info', 'bi bi-search',
 'open', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42203, 422, 'pending_approval', 'APP', 'Pending Approval', 30, 'warning', 'bi bi-hourglass-split',
 'open', 0, 0, NULL, NULL, 0, 0, 1, 1, 1),
(42204, 422, 'reserved', 'RES', 'Reserved', 40, 'primary', 'bi bi-bookmark-check-fill',
 'on_hold', 1, 0, 'edit', '["notes","paired_mw_id","paired_mp_id","is_shared","owner","co_owners"]', 0, 0, 1, 1, 1),
(42205, 422, 'accepted', 'ACC', 'Accepted', 50, 'success', 'bi bi-check-circle-fill',
 'won', 1, 0, 'edit', '["notes","paired_mw_id","paired_mp_id","is_shared","owner","co_owners"]', 0, 0, 1, 1, 1),
(42206, 422, 'cancelled', 'CAN', 'Cancelled', 60, 'danger', 'bi bi-x-circle',
 'cancelled', 1, 1, NULL, NULL, 0, 0, 1, 1, 1)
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
