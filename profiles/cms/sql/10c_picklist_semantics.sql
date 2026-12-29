-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Picklist Option Semantics & Domain Metadata (Shop Tier 4)
-- ============================================================================

INSERT INTO `t3_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(230, 90, 'unit', 'Unit of Measure', 'Catalog and inventory measurement units with precision rules', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `t3_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, `stage_category`,
 `meta_json`, `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(23001, 230, 'szt', 'pcs', 10, 'secondary', 'bi bi-box', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 1, 1, 1, 1),
(23002, 230, 'kpl', 'set', 20, 'secondary', 'bi bi-boxes', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 0, 1, 1, 1),
(23003, 230, 'opak', 'pack', 30, 'secondary', 'bi bi-archive', 'open',
 '{"quantity_format":"integer","decimal_places":0,"allow_decimal":false}', 0, 1, 1, 1),
(23007, 230, 'godz', 'hour', 60, 'primary', 'bi bi-clock', 'open',
 '{"quantity_format":"decimal_2","decimal_places":2,"allow_decimal":true}', 0, 1, 1, 1),
(23009, 230, 'usl', 'service', 80, 'info', 'bi bi-tools', 'open',
 '{"quantity_format":"decimal_2","decimal_places":2,"allow_decimal":true}', 0, 1, 1, 1),
(23013, 230, 'kg', 'kilogram', 120, 'warning', 'bi bi-box-seam', 'open',
 '{"quantity_format":"decimal_3","decimal_places":3,"allow_decimal":true}', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE `meta_json` = VALUES(`meta_json`);

-- Storefront Newsletter Status & Requested Action (#220, #952) & Order Status Semantics (#104)
INSERT INTO `t3_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(220, 146, 'newsletter_status', 'Newsletter Status',
 'Newsletter consent event status dictionary (subscribed, confirmed, unsubscribed, error)', 1, 1, 1, 1),
(952, 146, 'newsletter_requested_action', 'Newsletter Requested Action',
 'Storefront newsletter requested action dictionary', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `module_id` = VALUES(`module_id`),
    `label` = VALUES(`label`),
    `description` = VALUES(`description`);

INSERT INTO `t3_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`,
 `is_default`, `is_active`, `created_by`, `owner`)
VALUES
(22001, 220, 'subscribed', 'Subscribed', 10, 'azure', 'bi bi-envelope-plus', 1, 1, 1, 1),
(22002, 220, 'confirmed', 'Confirmed', 20, 'success', 'bi bi-check-circle', 0, 1, 1, 1),
(22003, 220, 'unsubscribed', 'Cancelled', 30, 'secondary', 'bi bi-slash-circle', 0, 1, 1, 1),
(22004, 220, 'error', 'Error', 40, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1),
(95201, 952, 'subscribe', 'Subscribe', 10, 'azure', 'bi bi-envelope-plus', 1, 1, 1, 1),
(95202, 952, 'confirm', 'Confirm', 20, 'success', 'bi bi-check2-circle', 0, 1, 1, 1),
(95203, 952, 'unsubscribe', 'Unsubscribe', 30, 'secondary', 'bi bi-box-arrow-right', 0, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `sort_order` = VALUES(`sort_order`),
    `color` = VALUES(`color`),
    `icon_class` = VALUES(`icon_class`),
    `is_default` = VALUES(`is_default`);

UPDATE `t3_core_picklist_value_records`
SET `stage_category` = CASE `value`
        WHEN 'delivered' THEN 'won'
        WHEN 'completed' THEN 'won'
        WHEN 'cancelled' THEN 'cancelled'
        WHEN 'refunded' THEN 'cancelled'
        ELSE 'open'
    END
WHERE `picklist_id` = 104
  AND `value` IN (
      'new', 'created', 'paid', 'in_progress', 'shipped', 'delivered', 'completed', 'cancelled', 'refunded'
  );
