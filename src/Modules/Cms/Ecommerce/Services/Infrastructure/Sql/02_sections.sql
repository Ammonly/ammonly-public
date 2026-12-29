-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Cms/Ecommerce/Services - Sections (Module 121 cms_services)
-- ============================================================================

INSERT INTO `t1_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(12101, 121, 'basic', 'Service Details', 'bi bi-tools', 10, 1, 1, 1, 1, 1),
(12102, 121, 'pricing', 'Pricing & Sale Window', 'bi bi-cash-coin', 20, 0, 1, 1, 1, 1),
(12104, 121, 'content', 'Media & Descriptions', 'bi bi-image', 40, 0, 1, 1, 1, 1),
(12109, 121, 'system', 'Publishing & System', 'bi bi-gear', 90, 0, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `name` = VALUES(`name`),
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `sort_order` = VALUES(`sort_order`),
    `is_active` = 1;
