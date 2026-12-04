-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Newsletter - Canonical Newsletter Category Picklist (#221)
-- ============================================================================

INSERT INTO `s_core_picklist_records`
(`id`, `module_id`, `name`, `label`, `description`, `is_active`,
 `is_system`, `status`, `special_access`, `created_by`, `owner`)
VALUES
(221, 125, 'newsletter_category', 'Newsletter Category',
 'Multi-channel newsletter topic and consent categories dictionary',
 1, 1, 'active', 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `description` = VALUES(`description`),
  `is_active` = 1;

INSERT INTO `s_core_picklist_value_records`
(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`,
 `color`, `icon_class`, `is_default`, `is_editable`, `is_active`, `created_by`, `owner`)
VALUES
(22101, 221, 'shop_news', 'NEWS', 'Notify me about store news',
 10, 'primary', 'bi bi-megaphone', 1, 1, 1, 1, 1),
(22102, 221, 'shop_promotions', 'PROMO', 'Promotions, special offers and discount codes',
 20, 'success', 'bi bi-tag', 0, 1, 1, 1, 1),
(22103, 221, 'product_updates', 'PROD', 'Product launches and technical updates',
 30, 'info', 'bi bi-box-seam', 0, 1, 1, 1, 1),
(22104, 221, 'b2b_partner', 'B2B', 'Commercial updates for B2B companies and partners',
 40, 'indigo', 'bi bi-building', 0, 1, 1, 1, 1),
(22105, 221, 'company_blog', 'BLOG', 'Company newsletter and knowledge base',
 50, 'teal', 'bi bi-journal-richtext', 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
  `label` = VALUES(`label`),
  `sort_order` = VALUES(`sort_order`),
  `color` = VALUES(`color`),
  `icon_class` = VALUES(`icon_class`),
  `is_active` = VALUES(`is_active`);
