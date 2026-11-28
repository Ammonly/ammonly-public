-- For full copyright and license information, please see the LICENSE.md file.

SET NAMES utf8mb4;

-- ============================================================================
-- Declarative Picklist Option Semantics & Domain Metadata (Shop Tier 4)
-- ============================================================================

INSERT INTO `s_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(230, 90, 'unit', 'Unit of Measure', 'Catalog and inventory measurement units with precision rules', 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `description` = VALUES(`description`);

INSERT INTO `s_core_picklist_value_records`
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

-- Storefront Newsletter Categories (#221) & Order Status Semantics (#104)
UPDATE `s_core_picklist_value_records`
SET `stage_category` = 'open',
    `meta_json` = CASE `value`
        WHEN 'shop_news' THEN '{"hex_color":"#206bc4","channel":"storefront"}'
        WHEN 'shop_promotions' THEN '{"hex_color":"#2fb344","channel":"storefront"}'
        WHEN 'product_updates' THEN '{"hex_color":"#17a2b8","channel":"storefront"}'
        WHEN 'b2b_partner' THEN '{"hex_color":"#ae3ec9","channel":"b2b"}'
        WHEN 'company_blog' THEN '{"hex_color":"#4263eb","channel":"cms"}'
        ELSE `meta_json`
    END
WHERE `picklist_id` = 221
  AND `value` IN ('shop_news', 'shop_promotions', 'product_updates', 'b2b_partner', 'company_blog');

UPDATE `s_core_picklist_value_records`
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
