-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Products - Sections (Module 120 cms_products)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(12001, 120, 'basic', 'Product Details', 'bi bi-box-seam', 10, 1, 1, 1, 1, 1),
(12002, 120, 'pricing', 'Pricing & Sale Window', 'bi bi-cash-coin', 20, 0, 1, 1, 1, 1),
(12003, 120, 'inventory', 'Stock & Logistics', 'bi bi-boxes', 30, 0, 1, 1, 1, 1),
(12004, 120, 'content', 'Media & Descriptions', 'bi bi-image', 40, 0, 1, 1, 1, 1),
(12005, 120, 'compliance', 'Compliance & Personalization', 'bi bi-shield-check', 50, 0, 1, 1, 1, 1),
(12009, 120, 'system', 'Publishing & System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
