-- For full copyright and license information, please see the LICENSE.md file.

-- ============================================================================
-- Domain Module: Shop/Customer - Sections (Module 125)
-- ============================================================================

INSERT INTO `p_core_section_records`
(`id`, `module_id`, `name`, `label`, `icon_class`, `sort_order`, `is_default`,
 `is_active`, `is_system`, `created_by`, `owner`)
VALUES
(125001, 125, 'customer_identity', 'Customer Account Details', 'bi bi-person-vcard', 10, 1, 1, 1, 1, 1),
(125002, 125, 'customer_b2b', 'B2B Company Details', 'bi bi-building', 20, 0, 1, 1, 1, 1),
(125003, 125, 'system_info', 'System Information', 'bi bi-cpu', 90, 0, 1, 1, 1, 1),
(126001, 126, 'company_details', 'Company Details', 'bi bi-building', 10, 1, 1, 1, 1, 1),
(127001, 127, 'contact_details', 'Contact Details', 'bi bi-person-vcard', 10, 1, 1, 1, 1, 1)
ON DUPLICATE KEY UPDATE
    `label` = VALUES(`label`),
    `icon_class` = VALUES(`icon_class`),
    `is_active` = 1;
