-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Leads - Picklists (Module 144: 1441..1442)
-- ============================================================================

INSERT INTO `p_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`,
 `is_system`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(1441, 144, 'shop_lead_type', 'Lead Target Type',
 'Target CRM organization entity for B2B lead synchronization',
 1, 1, 'active', 1, 1, 1),
(1442, 144, 'shop_lead_sync_status', 'Lead Sync Status',
 'Panel synchronization lifecycle state of a storefront B2B lead submission',
 1, 1, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label`       = VALUES(`label`),
    `description` = VALUES(`description`),
    `is_active`   = VALUES(`is_active`);

INSERT INTO `p_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`,
 `color`, `icon_class`, `is_default`, `is_editable`, `is_active`, `created_by`, `owner`)
VALUES
-- Picklist 1441: shop_lead_type
(144101, 1441, 'partner', 'PARTNER', 'Partner Lead', 10, 'indigo', 'bi bi-diagram-3', 1, 1, 1, 1, 1),
(144102, 1441, 'company', 'COMPANY', 'Company Lead', 20, 'blue', 'bi bi-building', 0, 1, 1, 1, 1),

-- Picklist 1442: shop_lead_sync_status
(144201, 1442, 'pending', 'PENDING', 'Pending Sync', 10, 'warning', 'bi bi-hourglass-split', 1, 1, 1, 1, 1),
(144202, 1442, 'synced', 'SYNCED', 'Synchronized', 20, 'success', 'bi bi-check2-circle', 0, 1, 1, 1, 1),
(144203, 1442, 'failed', 'FAILED', 'Sync Failed', 30, 'danger', 'bi bi-exclamation-triangle', 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `value`      = VALUES(`value`),
    `short_code` = VALUES(`short_code`),
    `label`      = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color`      = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`);
